<?php

namespace App\Services;

use App\Models\Certificate;
use App\Models\Contract;
use App\Models\Media;
use App\Models\PayrollPeriod;
use App\Models\Payslip;
use App\Models\PayslipSetting;
use App\Models\Remittance;
use App\Models\SiteSetting;
use App\Support\CertificateBlocks;
use App\Support\CertificateRenderer;
use App\Support\PayrollBatch;
use App\Support\PayrollMonthly;
use App\Support\PayrollRegister;
use Barryvdh\DomPDF\Facade\Pdf;
use Dompdf\Dompdf;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Certificates and payslips as PDF files. Logos are embedded, so the PDF engine never fetches a URL.
 */
class PdfRenderer
{
    private const PAYSLIP_PAPER = ['A4' => [595.28, 841.89], 'Letter' => [612, 792], 'Half-Letter' => [396, 612]];

    public function certificate(Certificate $certificate): string
    {
        $content = $certificate->content;
        $logo = $this->logo($content['logoId'] ?? null, 120, 56);
        $letterheadLogo = $this->logo(CertificateRenderer::letterheadLogoId($content['blocks']), CertificateRenderer::LETTERHEAD_LOGO_WIDTH, CertificateRenderer::LETTERHEAD_LOGO_HEIGHT);
        $paper = CertificateBlocks::PAPER_POINTS[$content['paperSize']] ?? CertificateBlocks::PAPER_POINTS['A4'];

        return $this->render('pdf.certificate', [
            'title' => "{$certificate->control_number} — {$certificate->employee_name}",
            'body' => CertificateRenderer::html($content['blocks'], [
                'companyName' => $content['companyName'],
                'font' => $content['font'],
                'logoUrl' => $logo['src'] ?? null,
                'logoSize' => $logo['size'] ?? null,
                'letterheadLogoUrl' => $letterheadLogo['src'] ?? null,
                'letterheadLogoSize' => $letterheadLogo['size'] ?? null,
                'pdf' => true,
            ]),
            'margin' => CertificateBlocks::marginBox($content['margin']),
            'void' => $certificate->isVoid(),
            'compact' => CertificateBlocks::font($content['font'])['points'] === 11,
            'carlito' => str_starts_with(CertificateBlocks::font($content['font'])['pdf'], 'Carlito'),
        ], $paper);
    }

    public function contract(Contract $contract): string
    {
        return $this->contracts(new Collection([$contract]), "{$contract->control_number} — {$contract->employee_name}");
    }

    /**
     * Contracts in one PDF, each starting on a new page. The names up the left margin are drawn on every
     * page of a contract except its last one (the signature and acknowledgement page), as on the office's
     * contract; the paper, margins and font are those of the first contract. $mark (such as DRAFT) is printed across
     * every page in place of VOID.
     *
     * @param  Collection<int, Contract>  $contracts
     */
    public function contracts(Collection $contracts, ?string $title = null, ?string $mark = null): string
    {
        $contracts = $contracts->values();
        $first = $contracts->first()->content;
        $font = CertificateBlocks::font($first['font']);
        $logo = $this->logo($first['logoId'] ?? null, 120, 56);
        $paper = CertificateBlocks::PAPER_POINTS[$first['paperSize']] ?? CertificateBlocks::PAPER_POINTS['A4'];
        $single = $contracts->count() === 1;
        $bodies = [];
        $sides = [];

        foreach ($contracts as $index => $contract) {
            $content = $contract->content;
            $bodies[] = CertificateRenderer::html($content['blocks'], [
                'companyName' => $content['companyName'],
                'font' => $content['font'],
                'logoUrl' => $logo['src'] ?? null,
                'logoSize' => $logo['size'] ?? null,
                'pdf' => true,
                'sideNamesOnCanvas' => true,
            ]).'<div id="cert-end-'.$index.'" class="cert-end"></div>';
            $sides[$index] = ['signers' => $this->sideSigners($content['blocks']), 'void' => $contract->isVoid()];
        }

        $pdf = Pdf::loadView('pdf.certificate', [
            'title' => $title ?? $contracts->count().' contracts',
            'body' => implode('<div class="cert-pagebreak"></div>', $bodies),
            'margin' => CertificateBlocks::marginBox($first['margin']),
            'void' => $single && ($mark !== null || $contracts->first()->isVoid()),
            'mark' => $mark ?? 'VOID',
            'compact' => $font['points'] === 11,
            'carlito' => str_starts_with($font['pdf'], 'Carlito'),
        ])->setOption(['isFontSubsettingEnabled' => true])->setPaper([0, 0, $paper[0], $paper[1]]);

        $dompdf = $pdf->getDomPDF();
        $this->registerCarlito($dompdf);

        // Note the page each contract ends on, from the marker after its text.
        $ends = [];
        $dompdf->setCallbacks([['event' => 'end_frame', 'f' => function ($frame, $canvas) use (&$ends): void {
            $node = $frame->get_node();

            if ($node instanceof \DOMElement && str_starts_with((string) $node->getAttribute('id'), 'cert-end-')) {
                $ends[(int) substr($node->getAttribute('id'), 9)] = $canvas->get_page_number();
            }
        }]]);
        $dompdf->render();

        $family = mb_strtolower(trim(explode(',', $font['pdf'])[0], " '\""));

        $dompdf->getCanvas()->page_script(function (int $page, int $count, $canvas, $fontMetrics) use ($ends, $sides, $family, $single, $paper, $mark): void {
            $owner = 0;

            while (isset($ends[$owner]) && $ends[$owner] < $page && isset($sides[$owner + 1])) {
                $owner++;
            }

            if ($page < ($ends[$owner] ?? $count)) {
                $this->drawSideNames($canvas, $fontMetrics, $sides[$owner]['signers'], $family);
            }

            if (! $single && ($mark !== null || $sides[$owner]['void'])) {
                $canvas->set_opacity(0.18);
                $canvas->text($paper[0] * 0.18, $paper[1] * 0.62, $mark ?? 'VOID', $fontMetrics->getFont('dejavu serif', 'bold'), $mark !== null ? 110 : 140, [0.784, 0.063, 0.18], 0, 0, 35);
                $canvas->set_opacity(1);
            }
        });

        return $dompdf->output();
    }

    /**
     * The names and titles of a contract's side-names block, as plain text.
     *
     * @param  list<array<string, mixed>>  $blocks
     * @return list<array{name: string, title: string}>
     */
    private function sideSigners(array $blocks): array
    {
        $plain = fn (mixed $text): string => trim(html_entity_decode(strip_tags(str_replace(['**', '~~'], '', (string) $text)), ENT_QUOTES));
        $signers = [];

        foreach ($blocks as $block) {
            if (($block['type'] ?? null) === 'sideNames') {
                foreach ($block['signers'] ?? [] as $signer) {
                    if ($plain($signer['name'] ?? '').$plain($signer['title'] ?? '') !== '') {
                        $signers[] = ['name' => $plain($signer['name'] ?? ''), 'title' => $plain($signer['title'] ?? '')];
                    }
                }
            }
        }

        return $signers;
    }

    /**
     * Each name and title up the left margin, read from bottom to top, beside a thin line: 160pt long,
     * one every 185pt from 156pt down the page, as on the office's Word contract.
     *
     * @param  list<array{name: string, title: string}>  $signers
     */
    private function drawSideNames($canvas, $fontMetrics, array $signers, string $family): void
    {
        $regular = $fontMetrics->getFont($family, 'normal') ?? $fontMetrics->getFont('dejavu sans', 'normal');
        $bold = $fontMetrics->getFont($family, 'bold') ?? $regular;
        $size = 9;

        foreach ($signers as $index => $signer) {
            $top = 156 + 185 * $index;
            $bottom = $top + 160;
            $canvas->line(49, $top, 49, $bottom, [0.067, 0.067, 0.067], 0.75);

            foreach ([[$signer['name'], $bold, 59.5], [$signer['title'], $regular, 70.3]] as [$text, $face, $baseline]) {
                if ($text === '') {
                    continue;
                }

                $width = $fontMetrics->getTextWidth($text, $face, $size);
                $start = ($top + $bottom) / 2 + $width / 2;
                $canvas->text($baseline, $start - $fontMetrics->getFontHeight($face, $size), $text, $face, $size, [0.067, 0.067, 0.067], 0, 0, -90);
            }
        }
    }

    public function contractFilename(Contract $contract): string
    {
        return $this->safeName("{$contract->control_number}-{$contract->employee_name}").'.pdf';
    }

    public function certificateFilename(Certificate $certificate): string
    {
        return $this->safeName("{$certificate->control_number}-{$certificate->employee_name}").'.pdf';
    }

    public function payslip(Payslip $payslip): string
    {
        $settings = PayslipSetting::current();
        $site = SiteSetting::current();
        $half = $settings->paper_size === 'Half-Letter';

        return $this->render('pdf.payslip', [
            'settings' => $settings,
            'companyName' => $settings->company_name ?: $site->company_name,
            'logo' => $settings->show_logo ? $this->logo($site->logo_id, 160, $half ? 30 : 42) : null,
            'period' => $payslip->period,
            'slip' => $payslip,
            'half' => $half,
        ], self::PAYSLIP_PAPER[$settings->paper_size] ?? self::PAYSLIP_PAPER['A4']);
    }

    /**
     * The COS payroll sheet for a period, Legal landscape.
     */
    public function payrollRegister(PayrollPeriod $period, ?string $batch = null): string
    {
        $logo = $this->logo(SiteSetting::current()->letterhead()['logoId'], CertificateRenderer::LETTERHEAD_LOGO_WIDTH, CertificateRenderer::LETTERHEAD_LOGO_HEIGHT);

        return $this->render('pdf.payroll-register', [
            'period' => $period,
            'register' => PayrollRegister::build($period, $batch),
            'letterhead' => PayrollRegister::letterhead($logo['src'] ?? null, $logo['size'] ?? null, true),
        ], [1008, 612]);
    }

    /**
     * The month's consolidated COS payroll (both halves), Legal landscape.
     *
     * @param  array<string, mixed>  $summary  from {@see PayrollMonthly::build()}
     */
    public function payrollMonthly(array $summary): string
    {
        $logo = $this->logo(SiteSetting::current()->letterhead()['logoId'], CertificateRenderer::LETTERHEAD_LOGO_WIDTH, CertificateRenderer::LETTERHEAD_LOGO_HEIGHT);

        return $this->render('pdf.payroll-monthly', [
            'summary' => $summary,
            'letterhead' => PayrollRegister::letterhead($logo['src'] ?? null, $logo['size'] ?? null, true),
        ], [1008, 612]);
    }

    public function payrollRegisterFilename(PayrollPeriod $period, ?string $batch = null): string
    {
        return $this->safeName("payroll-sheet-{$period->code}".($batch === null ? '' : '-batch-'.($batch === PayrollBatch::NONE ? 'none' : $batch))).'.pdf';
    }

    public function payslipFilename(Payslip $payslip): string
    {
        return $this->safeName("payslip-{$payslip->period->code}-".($payslip->employee_code ?: $payslip->id)).'.pdf';
    }

    /**
     * The disbursement voucher for a remittance. `$data` is the same set of values the voucher page uses.
     *
     * @param  array<string, mixed>  $data
     */
    public function voucher(array $data): string
    {
        return $this->render('pdf.voucher', [...$data, 'logo' => $this->logo($data['site']->logo_id, 70, 60)], [595.28, 841.89]);
    }

    public function voucherFilename(Remittance $remittance): string
    {
        return $this->safeName("voucher-{$remittance->kind->value}-{$remittance->year}-".sprintf('%02d', $remittance->month)).'.pdf';
    }

    /**
     * A PNG or JPEG logo as a data URI, sized to fit the box in points.
     *
     * @return array{src: string, size: array{0: float, 1: float}}|null
     */
    private function logo(?int $mediaId, int $maxWidth, int $maxHeight): ?array
    {
        $media = $mediaId ? Media::query()->find($mediaId) : null;

        if ($media === null || ! in_array($media->mime_type, ['image/png', 'image/jpeg'], true) || ! Storage::disk('local')->exists($media->path)) {
            return null;
        }

        $bytes = Storage::disk('local')->get($media->path);
        $dimensions = @getimagesizefromstring($bytes);

        if ($dimensions === false || $dimensions[0] === 0 || $dimensions[1] === 0) {
            return null;
        }

        $scale = min($maxWidth / $dimensions[0], $maxHeight / $dimensions[1]);

        return [
            'src' => "data:{$media->mime_type};base64,".base64_encode($bytes),
            'size' => [round($dimensions[0] * $scale, 2), round($dimensions[1] * $scale, 2)],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array{0: int|float, 1: int|float}  $paper  Page size in points
     */
    private function render(string $view, array $data, array $paper): string
    {
        $pdf = Pdf::loadView($view, $data)
            ->setOption(['isFontSubsettingEnabled' => true])
            ->setPaper([0, 0, $paper[0], $paper[1]]);

        $this->registerCarlito($pdf->getDomPDF());

        return $pdf->output();
    }

    /**
     * Carlito stands in for Calibri, which cannot be embedded. Registered once; the metrics cache goes to storage/fonts.
     */
    private function registerCarlito(Dompdf $dompdf): void
    {
        $metrics = $dompdf->getFontMetrics();

        if ($metrics->getFamily('carlito') !== null) {
            return;
        }

        File::ensureDirectoryExists(storage_path('fonts'));

        foreach (['normal' => 'Regular', 'bold' => 'Bold'] as $weight => $file) {
            foreach (['normal' => '', 'italic' => 'Italic'] as $style => $suffix) {
                $name = $weight === 'bold' && $suffix !== '' ? 'BoldItalic' : ($suffix !== '' ? 'Italic' : $file);
                $metrics->registerFont(['family' => 'carlito', 'weight' => $weight, 'style' => $style], resource_path("fonts/carlito/Carlito-{$name}.ttf"));
            }
        }
    }

    private function safeName(string $name): string
    {
        return trim(preg_replace('/-+/', '-', preg_replace('/[^\w.-]+/', '-', Str::ascii($name))), '-');
    }
}
