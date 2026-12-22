<?php

namespace App\Services;

use App\Enums\Classification;
use App\Enums\ContractStatus;
use App\Enums\EmploymentStatus;
use App\Enums\RateType;
use App\Exceptions\UserFacingException;
use App\Models\Contract;
use App\Models\ContractScope;
use App\Models\ContractSemester;
use App\Models\ContractSetting;
use App\Models\ContractTemplate;
use App\Models\DocumentSequence;
use App\Models\Employee;
use App\Models\SiteSetting;
use App\Models\User;
use App\Models\WageOrder;
use App\Support\CertificateBlocks;
use App\Support\ContractBlocks;
use App\Support\HrDate;
use App\Support\Money;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Issues Contracts of Service, one at a time or for a whole group in one go. The merged text is frozen
 * on the record, so a reprint is identical even after the template, the officials or the person change.
 *
 * @phpstan-import-type Terms from ContractBlocks
 */
class ContractService
{
    public const MAX_BULK = 300;

    /** Days into a term within which a new wage order still counts from the term's first day. */
    public const FIRST_WEEK = 7;

    /** @var Collection<int, ContractScope>|null */
    private ?Collection $activeScopes = null;

    /**
     * The starting terms of a person's next contract, taken from their record and the shared settings.
     *
     * @return array<string, mixed>
     */
    public function defaults(Employee $employee, ContractSetting $settings, ?string $termStart = null, ?string $termEnd = null): array
    {
        $employee->loadMissing(['station', 'unit']);
        $last = Contract::query()->where('employee_id', $employee->id)->where('status', ContractStatus::Valid->value)->orderByDesc('term_end')->first();

        $scope = $last?->scope ?? $this->scopesFor($employee)->first();

        return [
            'scope' => $scope?->id,
            'position' => (string) $employee->position,
            'office' => $last?->office ?: ($scope?->office ?: self::workPlaceOf($employee)),
            'place_of_service' => self::supervisor($last?->place_of_service ?: ($scope?->place_of_service ?: (string) ($settings->default_place_of_service ?: self::postOfficeOf($employee)))),
            'address' => (string) $employee->address,
            'term_start' => $termStart ?? '',
            'term_end' => $termEnd ?? '',
            ...$this->wage($employee, $last, $termStart ?: HrDate::today(), $termEnd ?: null),
        ];
    }

    /**
     * The daily wage a contract starting on $date offers: the minimum wage of the worker's region (or wage
     * area, such as Cotabato City) in force on that date, unless their pay history or last contract pays
     * more. Also says where it came from and which wage order applies.
     *
     * @return array{daily_wage: string, second_wage: string, second_wage_from: string, wage_key: string, wage_order: string, wage_source: string}
     */
    public function wage(Employee $employee, ?Contract $last, string $date, ?string $end = null): array
    {
        $pay = app(PayHistoryService::class);
        $region = $pay->regionOf($employee);
        // A wage order that takes effect in the term's first week counts from the start of the term.
        $settled = HrDate::addDays($date, self::FIRST_WEEK);
        $minimum = $pay->minimumFor($region, $settled, $pay->wageAreaOf($employee));
        $rate = $pay->rateOn($employee, $settled);
        $own = $rate?->rate_type === RateType::Daily ? (int) $rate->amount_centavos : $last?->daily_wage_centavos;
        $regional = $minimum !== null && ($own === null || $minimum->daily_rate_centavos >= $own);
        $centavos = $regional ? $minimum->daily_rate_centavos : $own;
        // A later wage order within the term (such as a second tranche) becomes the contract's second wage.
        $next = $regional && $end !== null ? self::nextOrder($minimum, $settled, $end) : null;

        return [
            'daily_wage' => $centavos === null ? '' : number_format($centavos / 100, 2, '.', ''),
            'second_wage' => $next ? number_format($next->daily_rate_centavos / 100, 2, '.', '') : '',
            'second_wage_from' => $next ? $next->effective_on->toDateString() : '',
            'wage_key' => $minimum ? self::wageKey($minimum) : ($region ? $region->value.'|' : ''),
            'wage_order' => $regional ? (string) ($next?->order_number ?: $minimum->order_number) : '',
            'wage_source' => match (true) {
                $regional => 'Regional minimum'.($minimum->order_number ? ' · '.$minimum->order_number : '').($next ? ' → ₱'.number_format($next->daily_rate_centavos / 100, 2).' from '.HrDate::format($next->effective_on) : ''),
                $own !== null => $rate ? 'Pay history (above the minimum)' : 'Last contract',
                default => $region ? "No wage order for {$region->value} yet" : 'No region on file',
            },
        ];
    }

    /**
     * The next wage order for the same region and area, after $after and no later than $end.
     */
    private static function nextOrder(WageOrder $current, string $after, string $end): ?WageOrder
    {
        return WageOrder::query()
            ->where('region', $current->region->value)
            ->where('area', (string) $current->area)
            ->where('effective_on', '>', $after)
            ->where('effective_on', '<=', $end)
            ->where('daily_rate_centavos', '>', $current->daily_rate_centavos)
            ->orderBy('effective_on')
            ->orderByDesc('daily_rate_centavos')
            ->first();
    }

    /**
     * The minimum daily wage of every region and wage area in force on a date, for choosing a worker's
     * wage on the issue screen. Keyed "Region|Area" (blank area for the whole region).
     *
     * @return array<string, array{label: string, centavos: int, order: string, effective: string, second_centavos: int|null, second_from: string|null}>
     */
    public function wageRates(string $date, ?string $end = null): array
    {
        $rates = [];
        $settled = HrDate::addDays($date, self::FIRST_WEEK);

        foreach (WageOrder::query()->where('effective_on', '<=', $settled)->orderByDesc('effective_on')->orderByDesc('daily_rate_centavos')->get() as $order) {
            $key = self::wageKey($order);

            if (isset($rates[$key])) {
                continue;
            }

            $next = $end !== null ? self::nextOrder($order, $settled, $end) : null;
            $rates[$key] = [
                'label' => $order->coverage,
                'centavos' => (int) $order->daily_rate_centavos,
                'order' => (string) ($next?->order_number ?: $order->order_number),
                'effective' => $order->effective_on->toDateString(),
                'second_centavos' => $next ? (int) $next->daily_rate_centavos : null,
                'second_from' => $next?->effective_on->toDateString(),
            ];
        }

        uksort($rates, fn (string $a, string $b): int => strcasecmp(str_replace('|', ' ', $a), str_replace('|', ' ', $b)));

        return $rates;
    }

    private static function wageKey(WageOrder $order): string
    {
        return $order->region->value.'|'.$order->area;
    }

    /**
     * The post office whose Postmaster supervises the worker: their branch (Cotabato City Post Office for
     * a worker at Datu Odin Sinsuat Post Office under it).
     */
    public static function postOfficeOf(Employee $employee): string
    {
        return trim((string) $employee->station?->name);
    }

    /**
     * Where the worker renders their services: their station/division/unit when they have one (Datu Odin
     * Sinsuat Post Office; a section is named with its branch), otherwise their branch.
     */
    public static function workPlaceOf(Employee $employee): string
    {
        $unit = trim((string) $employee->unit?->name);
        $branch = trim((string) $employee->station?->name);

        return match (true) {
            $unit === '' => $branch,
            (bool) preg_match('/post\s*office/i', $unit) || $branch === '' || str_contains(mb_strtolower($unit), mb_strtolower($branch)) => $unit,
            default => "{$unit}, {$branch}",
        };
    }

    /**
     * Who supervises the worker, as the contract's place-of-service clause names them: a post office alone
     * becomes its Postmaster ("Tagum City Post Office" → "Postmaster of Tagum City Post Office"); a named
     * official or section is kept as typed.
     */
    public static function supervisor(string $text): string
    {
        $text = trim($text);

        return $text !== '' && preg_match('/post\s*office/i', $text) && ! preg_match('/\b(postmaster|chief|head|director|manager|supervisor|officer)\b/i', $text)
            ? 'Postmaster of '.$text
            : $text;
    }

    /**
     * The active scopes of service whose position is the worker's, written loosely as people type it:
     * "Acting Letter Carrier" is a Letter Carrier, "Sorter/ Encoder" a Sorter/Encoder, "Statistic Staff" a
     * Statistical Staff, "Maintenance" a Maintenance Staff.
     *
     * @return Collection<int, ContractScope>
     */
    public function scopesFor(Employee $employee): Collection
    {
        $this->activeScopes ??= ContractScope::query()->where('active', true)->orderBy('name')->get();

        $position = self::positionKey((string) $employee->position);
        $exact = $this->activeScopes->filter(fn (ContractScope $scope): bool => $position !== '' && self::positionKey((string) $scope->position) === $position)->values();

        // A position that names a scope exactly goes there only; loose matches are for the rest.
        return $exact->isNotEmpty() ? $exact : $this->activeScopes->filter(fn (ContractScope $scope): bool => self::samePosition((string) $employee->position, (string) $scope->position))->values();
    }

    /**
     * True when the worker belongs to the scope: their last valid contract used it, or they have no such
     * contract and their position is the scope's.
     */
    public function belongsToScope(Employee $employee, ContractScope $scope): bool
    {
        $last = Contract::query()->where('employee_id', $employee->id)->where('status', ContractStatus::Valid->value)->whereNotNull('contract_scope_id')->orderByDesc('term_end')->value('contract_scope_id');

        return $last !== null ? (int) $last === $scope->id : $this->scopesFor($employee)->contains('id', $scope->id);
    }

    /**
     * A position as letters only, without "Acting": "Sorter/ Encoder" becomes "sorterencoder".
     */
    public static function positionKey(string $position): string
    {
        return (string) preg_replace('/[^a-z]/', '', (string) preg_replace('/\bacting\b/i', '', mb_strtolower($position)));
    }

    public static function samePosition(string $a, string $b): bool
    {
        [$a, $b] = [self::positionKey($a), self::positionKey($b)];

        if ($a === '' || $b === '') {
            return false;
        }

        return $a === $b || str_starts_with($a, $b) || str_starts_with($b, $a) || levenshtein($a, $b) <= 2;
    }

    /**
     * Active COS workers who have no valid contract overlapping the term, for the issue screen.
     *
     * @return list<Employee>
     */
    public function candidates(string $termStart, string $termEnd): array
    {
        return Employee::query()->with('station')
            ->where('classification', Classification::Cos->value)
            ->where('employment_status', EmploymentStatus::Active->value)
            ->whereNotExists(fn ($query) => $query->from('contracts')
                ->whereColumn('contracts.employee_id', 'employees.id')
                ->where('contracts.status', ContractStatus::Valid->value)
                ->where('contracts.term_start', '<=', $termEnd)
                ->where('contracts.term_end', '>=', $termStart))
            ->orderBy('full_name')
            ->limit(self::MAX_BULK + 1)
            ->get()
            ->all();
    }

    /**
     * The frozen content of a contract. Its keys match the certificate content, so the same renderers draw it.
     *
     * @param  Terms  $terms
     * @return array{blocks: list<array<string, mixed>>, paperSize: string, font: string, margin: string, companyName: string, logoId: int|null}
     */
    public function compose(ContractTemplate $template, Employee $employee, array $terms, string $issuedDate, ?string $controlNumber): array
    {
        $site = SiteSetting::current();
        $scope = ($terms['contract_scope_id'] ?? null) ? ContractScope::query()->find($terms['contract_scope_id']) : null;
        $values = ContractBlocks::values($employee, $terms, ContractSetting::current(), $issuedDate, $controlNumber, $site->company_name, $scope);

        return [
            'blocks' => CertificateBlocks::merge(CertificateBlocks::sanitize($template->blocks, ContractBlocks::fields()), $values),
            'paperSize' => $template->paper_size,
            'font' => $template->font,
            'margin' => $template->margin,
            'companyName' => $site->company_name,
            'logoId' => $site->logo_id,
        ];
    }

    /**
     * Issue one contract.
     *
     * @param  array<string, mixed>  $row  The fields of {@see self::terms()}
     *
     * @throws UserFacingException
     */
    public function issue(User $user, ?int $templateId, ?int $employeeId, array $row, ?string $issuedDate): Contract
    {
        return $this->issueMany($user, $templateId, [[...$row, 'employee' => $employeeId]], $issuedDate)[0];
    }

    /**
     * Issue a contract for each row, all or none. Every row is checked first, and the messages name the row.
     * Each contract belongs to a semester: the one given, whose dates it must fit in, or else the one its
     * term starts in (created with the usual dates if needed). A closed semester takes no new contracts.
     *
     * @param  list<array<string, mixed>>  $rows  Each with `employee` and the fields of {@see self::terms()}
     * @return list<Contract>
     *
     * @throws UserFacingException
     */
    public function issueMany(User $user, ?int $templateId, array $rows, ?string $issuedDate, ?ContractSemester $semester = null): array
    {
        [$template, $issuedDate, $needsScope] = $this->batch($templateId, $rows, $issuedDate, $semester);
        $settings = ContractSetting::current();

        return DB::transaction(function () use ($user, $template, $rows, $issuedDate, $settings, $needsScope, $semester): array {
            $employees = Employee::query()->with(['station', 'unit'])->whereIn('id', array_filter(array_map(fn (array $row): int => (int) ($row['employee'] ?? 0), $rows)))->lockForUpdate()->get()->keyBy('id');
            $prepared = [];
            $errors = [];

            foreach (array_values($rows) as $index => $row) {
                $check = $this->checkRow($employees->get((int) ($row['employee'] ?? 0)), $row, $settings, $needsScope, $semester, $prepared, true, false);
                $name = $check['employee']?->full_name ?? 'Row '.($index + 1);

                if ($check['errors'] !== []) {
                    foreach ($check['errors'] as $message) {
                        $errors[] = "{$name}: {$message}";
                    }

                    continue;
                }

                $prepared[] = [$check['employee'], $check['terms'], $check['semester']];
            }

            if ($errors !== []) {
                throw new UserFacingException(implode("\n", array_slice($errors, 0, 10)).(count($errors) > 10 ? "\n…and ".(count($errors) - 10).' more.' : ''));
            }

            $contracts = [];

            foreach ($prepared as [$employee, $terms, $home]) {
                $controlNumber = DocumentSequence::nextContractNumber($template->prefix, (int) substr($issuedDate, 0, 4));
                $contract = new Contract(['template_id' => $template->id, 'employee_id' => $employee->id]);
                $contract->forceFill([
                    'semester_id' => $home->id,
                    'control_number' => $controlNumber,
                    'template_name' => $template->name,
                    'employee_name' => ContractBlocks::values($employee, $terms, $settings, $issuedDate, null, '')['fullName'],
                    ...$terms,
                    'content' => $this->compose($template, $employee, $terms, $issuedDate, $controlNumber),
                    'issued_by' => $user->id,
                    'issued_by_name' => $user->name,
                    'status' => ContractStatus::Valid,
                ])->save();
                $contracts[] = $contract;
            }

            return $contracts;
        });
    }

    /**
     * Check a batch before anything is issued: every row with the same checks issuing runs, plus warnings
     * for what looks wrong but may be intended. Nothing is saved and no number is taken.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array{index: int, employee: Employee|null, terms: array<string, mixed>|null, semester: ContractSemester|null, errors: list<string>, warnings: list<string>, contract: Contract|null}>
     *
     * @throws UserFacingException for a problem with the whole batch (template, date issued, semester)
     */
    public function review(?int $templateId, array $rows, ?string $issuedDate, ?ContractSemester $semester = null): array
    {
        [$template, $issuedDate, $needsScope] = $this->batch($templateId, $rows, $issuedDate, $semester);
        $settings = ContractSetting::current();
        $employees = Employee::query()->with(['station', 'unit'])->whereIn('id', array_filter(array_map(fn (array $row): int => (int) ($row['employee'] ?? 0), $rows)))->get()->keyBy('id');
        $prepared = [];
        $results = [];

        foreach (array_values($rows) as $index => $row) {
            $check = $this->checkRow($employees->get((int) ($row['employee'] ?? 0)), $row, $settings, $needsScope, $semester, $prepared, false, true);

            if ($check['errors'] === []) {
                $prepared[] = [$check['employee'], $check['terms'], $check['semester']];
            }

            // An unsaved contract, as it would be issued, for the preview.
            $preview = null;

            if ($check['terms'] !== null && $check['employee'] !== null) {
                $preview = new Contract(['template_id' => $template->id, 'employee_id' => $check['employee']->id]);
                $preview->forceFill([
                    ...$check['terms'],
                    'control_number' => 'DRAFT',
                    'template_name' => $template->name,
                    'employee_name' => ContractBlocks::values($check['employee'], $check['terms'], $settings, $issuedDate, null, '')['fullName'],
                    'content' => $this->compose($template, $check['employee'], $check['terms'], $issuedDate, null),
                    'status' => ContractStatus::Valid,
                ]);
            }

            $results[] = ['index' => $index, ...$check, 'contract' => $preview];
        }

        return $results;
    }

    /**
     * The checks that apply to a whole batch.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{0: ContractTemplate, 1: string, 2: bool} template, date issued, whether the template needs a scope
     *
     * @throws UserFacingException
     */
    private function batch(?int $templateId, array $rows, ?string $issuedDate, ?ContractSemester $semester): array
    {
        $template = $templateId ? ContractTemplate::query()->find($templateId) : null;

        if ($template === null) {
            throw new UserFacingException('Choose a contract template.');
        }

        if (! $template->active) {
            throw new UserFacingException('This contract template is inactive. Activate it or choose another one.');
        }

        $issuedDate = $issuedDate ?: HrDate::today();

        if (! HrDate::isValid($issuedDate)) {
            throw new UserFacingException('Enter a valid date issued.');
        }

        if ($rows === []) {
            throw new UserFacingException('Choose at least one person.');
        }

        if (count($rows) > self::MAX_BULK) {
            throw new UserFacingException('Issue at most '.self::MAX_BULK.' contracts at a time.');
        }

        if ($semester?->isClosed()) {
            throw new UserFacingException("{$semester->label} is closed. Reopen it to issue contracts.");
        }

        // Layout errors surface before a number is claimed.
        $blocks = CertificateBlocks::sanitize($template->blocks, ContractBlocks::fields());

        return [$template, $issuedDate, str_contains((string) json_encode($blocks), '{{scopeOfService}}')];
    }

    /**
     * One row's errors (it cannot be issued) and warnings (it can, but check it). $create saves a missing semester;
     * $strict also refuses a blank address, office or supervisor.
     *
     * @param  array<string, mixed>  $row
     * @param  list<array{0: Employee, 1: array<string, mixed>, 2: ContractSemester}>  $prepared
     * @return array{employee: Employee|null, terms: array<string, mixed>|null, semester: ContractSemester|null, errors: list<string>, warnings: list<string>}
     */
    private function checkRow(?Employee $employee, array $row, ContractSetting $settings, bool $needsScope, ?ContractSemester $semester, array $prepared, bool $create, bool $strict): array
    {
        $result = ['employee' => $employee, 'terms' => null, 'semester' => null, 'errors' => [], 'warnings' => []];

        if ($employee === null) {
            $result['errors'][] = 'is not an employee.';

            return $result;
        }

        try {
            $terms = $this->terms($row, $settings);
        } catch (InvalidArgumentException $exception) {
            $result['errors'][] = $exception->getMessage();

            return $result;
        }

        $result['terms'] = $terms;
        $missing = array_keys(array_filter(['an address' => $terms['address'], 'an office (where services are rendered)' => $terms['office'], 'a supervisor (place of service)' => $terms['place_of_service']], fn (string $value): bool => trim($value) === ''));

        // The review insists on what a printed contract needs; issuing directly (tests, one-off calls) does not.
        foreach ($strict ? $missing : [] as $what) {
            $result['errors'][] = "needs {$what}.";
        }

        if ($needsScope && $terms['contract_scope_id'] === null) {
            $result['errors'][] = 'needs a scope of service.';
        }

        if ($employee->employment_status !== EmploymentStatus::Active) {
            $result['errors'][] = 'is not active (status: '.$employee->employment_status?->value.').';
        }

        try {
            $this->assertNoOverlap($employee, $terms, $prepared);
        } catch (InvalidArgumentException $exception) {
            $result['errors'][] = $exception->getMessage();
        }

        try {
            $result['semester'] = $this->semesterFor($semester, $terms, $create);
        } catch (InvalidArgumentException $exception) {
            $result['errors'][] = $exception->getMessage();
        }

        $result['warnings'] = $this->warnings($employee, $terms);

        return $result;
    }

    /**
     * What looks wrong but may be intended: a wage below or different from the regional minimum, a missing
     * wage order, an unusual term, a placeholder employee ID.
     *
     * @param  array<string, mixed>  $terms
     * @return list<string>
     */
    private function warnings(Employee $employee, array $terms): array
    {
        $warnings = [];
        $pay = app(PayHistoryService::class);
        $minimum = $pay->minimumFor($pay->regionOf($employee), HrDate::addDays($terms['term_start'], self::FIRST_WEEK), $pay->wageAreaOf($employee));
        $money = fn (int $centavos): string => '₱'.number_format($centavos / 100, 2);

        if ($employee->classification !== Classification::Cos) {
            $warnings[] = 'is not classified as COS ('.$employee->classification?->value.').';
        }

        if ($minimum === null) {
            $warnings[] = 'has no regional minimum wage on file to check the wage against.';
        } elseif ($terms['daily_wage_centavos'] < $minimum->daily_rate_centavos) {
            $warnings[] = 'daily wage '.$money($terms['daily_wage_centavos']).' is below the regional minimum of '.$money($minimum->daily_rate_centavos).'.';
        }

        if ($terms['second_wage_centavos'] !== null && $terms['second_wage_from'] !== null && ($terms['second_wage_from'] <= $terms['term_start'] || $terms['second_wage_from'] > $terms['term_end'])) {
            $warnings[] = 'second wage starts outside the term.';
        }

        if ($terms['second_wage_centavos'] !== null && $terms['second_wage_centavos'] <= $terms['daily_wage_centavos']) {
            $warnings[] = 'second wage is not higher than the first.';
        }

        if (trim((string) $terms['wage_order']) === '' && $terms['second_wage_centavos'] !== null) {
            $warnings[] = 'has a second wage but no wage order number.';
        }

        $span = HrDate::diff($terms['term_start'], HrDate::addDays($terms['term_end'], 1));
        $months = $span ? $span['years'] * 12 + $span['months'] : 0;

        if ($months < 1 || $months > 6 || ($months === 6 && $span['days'] > 0)) {
            $warnings[] = 'term is '.($months < 1 ? 'shorter than a month' : 'longer than six months').'.';
        }

        if ($employee->date_hired !== null && $terms['term_start'] < $employee->date_hired->toDateString()) {
            $warnings[] = 'term starts before the date hired ('.HrDate::format($employee->date_hired).').';
        }

        if (preg_match('/^(TEMP-|0+(-0+)?\d{0,3}$)/', (string) $employee->employee_id)) {
            $warnings[] = 'has a temporary employee ID ('.$employee->employee_id.').';
        }

        return $warnings;
    }

    /**
     * Voiding is the only change an issued contract accepts, and it cannot be undone.
     *
     * @throws UserFacingException without a reason, or when it is already void
     */
    public function void(Contract $contract, ?string $reason): void
    {
        $reason = trim((string) $reason);

        if ($contract->isVoid()) {
            throw new UserFacingException('This contract is already void. Issue a new one instead.');
        }

        if ($contract->semester?->isClosed()) {
            throw new UserFacingException("{$contract->semester->label} is closed. Reopen it to void this contract.");
        }

        if ($reason === '') {
            throw new UserFacingException('Give a reason for voiding the contract.');
        }

        $contract->forceFill([
            'status' => ContractStatus::Void,
            'void_reason' => mb_substr($reason, 0, 300),
            'voided_at' => now(),
        ])->save();
    }

    /**
     * Check one row of terms and turn it into stored values.
     *
     * @param  array<string, mixed>  $row
     * @return Terms
     *
     * @throws InvalidArgumentException with a message that finishes "{name}: …"
     */
    public function terms(array $row, ContractSetting $settings): array
    {
        $text = fn (string $key, int $max): string => mb_substr(trim((string) ($row[$key] ?? '')), 0, $max);
        $start = $text('term_start', 10);
        $end = $text('term_end', 10);

        if (! HrDate::isValid($start) || ! HrDate::isValid($end)) {
            throw new InvalidArgumentException('needs a start and end date (YYYY-MM-DD).');
        }

        if ($end < $start) {
            throw new InvalidArgumentException('ends before it starts.');
        }

        if ($text('position', 120) === '') {
            throw new InvalidArgumentException('needs a position.');
        }

        try {
            $daily = Money::toCentavos($row['daily_wage'] ?? null);
            $second = Money::toCentavos($row['second_wage'] ?? null);
        } catch (InvalidArgumentException $exception) {
            throw new InvalidArgumentException('wage '.$exception->getMessage().'.');
        }

        if ($daily <= 0) {
            throw new InvalidArgumentException('needs a daily wage.');
        }

        $secondFrom = $text('second_wage_from', 10);

        if ($second > 0 && ! HrDate::isValid($secondFrom)) {
            throw new InvalidArgumentException('has a second wage but no valid date for it to start.');
        }

        $premium = (int) ($row['premium_percent'] ?? $settings->premium_percent);

        if ($premium < 0 || $premium > 100) {
            throw new InvalidArgumentException('premium must be between 0 and 100 percent.');
        }

        return [
            'position' => $text('position', 120),
            'office' => $text('office', 160),
            'place_of_service' => mb_substr(self::supervisor($text('place_of_service', 160) ?: (string) $settings->default_place_of_service), 0, 160),
            'address' => $text('address', 255),
            'term_start' => $start,
            'term_end' => $end,
            'daily_wage_centavos' => $daily,
            'second_wage_centavos' => $second > 0 ? $second : null,
            'second_wage_from' => $second > 0 ? $secondFrom : null,
            'wage_order' => ($text('wage_order', 255) ?: (string) $settings->wage_order) ?: null,
            'premium_percent' => $premium,
            'contract_scope_id' => ContractScope::query()->whereKey((int) ($row['scope'] ?? 0))->value('id'),
        ];
    }

    /**
     * The semester a contract goes in.
     *
     * @param  Terms  $terms
     *
     * @throws InvalidArgumentException when it doesn't fit the chosen semester, or its semester is closed
     */
    private function semesterFor(?ContractSemester $semester, array $terms, bool $create = true): ContractSemester
    {
        if ($semester !== null) {
            if (! $semester->covers($terms['term_start'], $terms['term_end'])) {
                throw new InvalidArgumentException('dates must fall within '.$semester->label.' ('.HrDate::format($semester->term_start).' – '.HrDate::format($semester->term_end).').');
            }

            return $semester;
        }

        $home = ContractSemester::forDate($terms['term_start'], $create);

        if ($home->isClosed()) {
            throw new InvalidArgumentException("starts in {$home->label}, which is closed. Reopen it first.");
        }

        return $home;
    }

    /**
     * @param  Terms  $terms
     * @param  list<array{0: Employee, 1: array<string, mixed>, 2?: ContractSemester}>  $prepared  Rows already accepted in this batch
     *
     * @throws InvalidArgumentException
     */
    private function assertNoOverlap(Employee $employee, array $terms, array $prepared): void
    {
        $existing = Contract::query()
            ->where('employee_id', $employee->id)
            ->where('status', ContractStatus::Valid->value)
            ->where('term_start', '<=', $terms['term_end'])
            ->where('term_end', '>=', $terms['term_start'])
            ->first();

        if ($existing !== null) {
            throw new InvalidArgumentException("already has contract {$existing->control_number} from ".HrDate::format($existing->term_start).' to '.HrDate::format($existing->term_end).'. Void it first, or choose other dates.');
        }

        foreach ($prepared as [$other, $otherTerms]) {
            if ($other->id === $employee->id && $otherTerms['term_start'] <= $terms['term_end'] && $otherTerms['term_end'] >= $terms['term_start']) {
                throw new InvalidArgumentException('is listed twice with overlapping dates.');
            }
        }
    }
}
