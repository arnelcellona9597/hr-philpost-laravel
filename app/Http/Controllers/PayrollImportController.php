<?php

namespace App\Http\Controllers;

use App\Exceptions\UserFacingException;
use App\Http\Controllers\Concerns\RespondsToForms;
use App\Models\PayrollPeriod;
use App\Services\PayrollImport;
use App\Support\HrDate;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * Loads attendance, batches and deductions from the office's monthly payroll workbook into the month's
 * payroll halves: upload, check every row, then load.
 */
class PayrollImportController extends Controller
{
    use RespondsToForms;

    private const CACHE_MINUTES = 60;

    public function create(Request $request): View
    {
        Gate::authorize('create', PayrollPeriod::class);

        $today = Carbon::parse(HrDate::today());

        return view('payroll.import', [
            'year' => (int) ($request->query('year') ?: $today->year),
            'month' => (int) ($request->query('month') ?: $today->month),
        ]);
    }

    public function check(Request $request, PayrollImport $import): View|RedirectResponse
    {
        Gate::authorize('create', PayrollPeriod::class);

        $file = $request->file('file');
        $year = (int) $request->input('year');
        $month = (int) $request->input('month');

        if ($file === null || ! $file->isValid() || strtolower($file->getClientOriginalExtension()) !== 'xlsx' || $file->getSize() > 10 * 1024 * 1024) {
            return $this->refused('Choose the payroll workbook (.xlsx, up to 10 MB).');
        }

        if ($year < 2000 || $year > 2100 || $month < 1 || $month > 12) {
            return $this->refused('Choose the month and year of the payroll.');
        }

        try {
            $plan = $import->plan($file->getRealPath(), $year, $month);
        } catch (UserFacingException $exception) {
            return $this->refused($exception->getMessage());
        }

        $token = Str::random(40);
        Cache::put($this->key($token), ['user' => $request->user()->id, 'plan' => $plan], now()->addMinutes(self::CACHE_MINUTES));

        return view('payroll.import-check', ['plan' => $plan, 'token' => $token, 'filename' => $file->getClientOriginalName()]);
    }

    public function commit(Request $request, PayrollImport $import): RedirectResponse
    {
        Gate::authorize('create', PayrollPeriod::class);

        $stored = Cache::pull($this->key((string) $request->input('token')));

        if (! is_array($stored) || $stored['user'] !== $request->user()->id) {
            return $this->flash(redirect()->route('payroll.import'), 'This check has expired. Upload the file again.', 'error');
        }

        $plan = $stored['plan'];

        foreach ($plan['halves'] as $half) {
            if ($half['period_id'] && ($period = PayrollPeriod::query()->find($half['period_id']))) {
                Gate::authorize('update', $period);
            }
        }

        $result = $import->commit($plan);
        $message = "{$result['updated']} payslip(s) were filled in from the file.";

        if ($result['skipped'] !== []) {
            $message .= ' Not loaded: '.implode('; ', $result['skipped']).'.';
        }

        if ($result['errors'] !== []) {
            return $this->flash(redirect()->route('payroll.index', ['year' => $plan['year'], 'month' => $plan['month']]), $message.' Nothing was saved for a half with errors: '.implode(' ', array_slice($result['errors'], 0, 5)), 'error');
        }

        return $this->flash(redirect()->route('payroll.index', ['year' => $plan['year'], 'month' => $plan['month']]), $message);
    }

    private function key(string $token): string
    {
        return 'payroll-import:'.$token;
    }
}
