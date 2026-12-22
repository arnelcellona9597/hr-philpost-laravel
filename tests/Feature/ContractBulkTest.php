<?php

use App\Enums\Classification;
use App\Enums\EmploymentStatus;
use App\Models\Contract;
use App\Models\ContractScope;
use App\Models\ContractSemester;
use App\Models\ContractSetting;
use App\Models\ContractTemplate;
use App\Models\Employee;
use App\Models\User;
use App\Services\ContractService;

function bulkWorker(string $lastName, string $position): Employee
{
    return Employee::factory()->create(['classification' => Classification::Cos, 'employment_status' => EmploymentStatus::Active, 'last_name' => $lastName, 'first_name' => 'Test', 'middle_name' => null, 'extension' => null, 'position' => $position, 'date_hired' => '2026-01-05']);
}

beforeEach(function () {
    $this->hr = User::factory()->create();
    signIn($this->hr);
    $this->travelTo('2026-12-22 10:00:00');
    $this->template = ContractTemplate::query()->firstOrFail();
    $this->semester = ContractSemester::query()->create([...ContractSemester::defaultsFor(2027, 1), 'template_id' => $this->template->id]);
    ContractSetting::current()->update(['area_director_name' => 'Ana R. Reyes', 'adfin_chief_name' => 'Ben T. Santos', 'hrm_chief_name' => 'Carla M. Lim', 'budget_officer_name' => 'Dan P. Cruz']);
    $this->carriers = ContractScope::query()->where('key', 'letter-carrier')->firstOrFail();
});

it('treats positions as the same however they are typed', function (string $employee, string $scope, bool $same) {
    expect(ContractService::samePosition($employee, $scope))->toBe($same);
})->with([
    ['Acting Letter Carrier', 'Letter Carrier', true],
    ['Sorter/ Encoder', 'Sorter/Encoder', true],
    ['Statistic Staff', 'Statistical Staff', true],
    ['Maintenance', 'Maintenance Staff', true],
    ['Acting Driver Courier', 'Driver Courier', true],
    ['Counter Teller', 'Letter Carrier', false],
    ['Cashier', 'Counter Teller', false],
]);

it('lists only the workers under the chosen scope for the chosen semester, ready to tick', function () {
    $ana = bulkWorker('Abad', 'Acting Letter Carrier');
    $ben = bulkWorker('Bautista', 'Letter Carrier');
    bulkWorker('Cruz', 'Counter Teller');

    $page = $this->get("/contracts/new?scope={$this->carriers->id}&semester={$this->semester->id}")->assertOk()
        ->assertSee('Abad, Test')->assertSee('Bautista, Test')->assertDontSee('Cruz, Test')
        ->assertSee('Issuing for')->assertSee('1st Semester 2027');

    expect(collect($page->viewData('rows'))->pluck('scope')->unique()->all())->toBe([$this->carriers->id])
        ->and($page->viewData('termStart'))->toBe('2027-01-01');
});

it('issues the ticked workers, then shows them together to preview, print or download', function () {
    $ana = bulkWorker('Abad', 'Acting Letter Carrier');
    $ben = bulkWorker('Bautista', 'Acting Letter Carrier');
    $row = fn (Employee $employee): array => ['selected' => true, 'employee' => $employee->id, 'position' => 'Letter Carrier', 'office' => 'Area Office', 'place_of_service' => 'Area Office', 'address' => 'Sample St.', 'daily_wage' => '540', 'scope' => $this->carriers->id];

    $response = $this->post('/contracts', ['template' => $this->template->id, 'semester' => $this->semester->id, 'issued_date' => '2026-12-22', 'term_start' => '2027-01-01', 'term_end' => '2027-06-30', 'grid' => json_encode([$row($ana), $row($ben)])]);
    $ids = Contract::query()->orderBy('id')->pluck('id')->implode(',');

    $response->assertRedirect('/contracts/batch?ids='.urlencode($ids));
    $this->get('/contracts/batch?ids='.$ids)->assertOk()->assertSee('2 contracts')->assertSee('Letter Carrier')->assertSee('1st Semester 2027')->assertSee('Preview &amp; print all', false);

    $pdf = $this->get('/contracts/print?ids='.$ids)->assertOk();
    expect($pdf->headers->get('Content-Type'))->toBe('application/pdf')->and($pdf->headers->get('Content-Disposition'))->toStartWith('inline');

    $this->get("/contracts?scope={$this->carriers->id}&year=2027&semester=1&status=Valid")->assertOk()->assertSee('COS-2026-0001')->assertSee('COS-2026-0002');
    $this->get('/contracts?scope='.ContractScope::query()->whereKeyNot($this->carriers->id)->value('id'))->assertOk()->assertDontSee('COS-2026-0001');
    $this->get("/contracts/semesters/{$this->semester->id}?scope={$this->carriers->id}")->assertOk()->assertSee('COS-2026-0002');
});

it('refuses to print nothing, or too many at once', function () {
    $this->get('/contracts/print?ids=')->assertRedirect('/contracts');
});

it('puts a worker under the scope that names their position exactly, before any loose match', function () {
    $sorter = bulkWorker('Sorter', 'Sorter/ Encoder');
    $dispatcher = bulkWorker('Dispatcher', 'Sorter/Encoder/Dispatcher');
    $service = app(ContractService::class);
    $names = fn (Employee $employee): array => $service->scopesFor($employee)->pluck('name')->all();

    expect($names($sorter))->toBe(['Sorter/Encoder – Mail Distribution Center', 'Sorter/Encoder – Post Office'])
        ->and($names($dispatcher))->toBe(['Sorter/Encoder/Dispatcher – Mail Distribution Center']);
});
