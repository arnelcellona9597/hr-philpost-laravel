<?php

use App\Enums\Classification;
use App\Enums\EmploymentStatus;
use App\Exceptions\UserFacingException;
use App\Models\Branch;
use App\Models\Contract;
use App\Models\ContractScope;
use App\Models\ContractSemester;
use App\Models\ContractSetting;
use App\Models\ContractTemplate;
use App\Models\Employee;
use App\Models\User;
use App\Services\ContractService;

function semesterWorker(array $attributes = []): Employee
{
    return Employee::factory()->create([
        'classification' => Classification::Cos,
        'employment_status' => EmploymentStatus::Active,
        'date_hired' => '2026-01-05',
        'position' => 'Mail Handler',
        ...$attributes,
    ]);
}

/**
 * @return array<string, mixed>
 */
function semesterRow(Employee $employee, array $overrides = []): array
{
    return [
        'employee' => $employee->id,
        'position' => 'Mail Handler',
        'office' => 'Sample Area Office',
        'place_of_service' => 'Postmaster of Sample Post Office',
        'address' => 'Sample City',
        'term_start' => '2027-01-01',
        'term_end' => '2027-06-30',
        'daily_wage' => '540',
        'scope' => ContractScope::query()->where('key', 'letter-carrier')->value('id'),
        ...$overrides,
    ];
}

beforeEach(function () {
    $this->admin = User::factory()->systemAdmin()->create();
    $this->staff = User::factory()->create();
    signIn($this->staff);
    $this->travelTo('2026-12-17 10:00:00');
    $this->template = ContractTemplate::query()->firstOrFail();
    ContractSetting::current()->update(['area_director_name' => 'Ana R. Reyes', 'adfin_chief_name' => 'Ben T. Santos', 'hrm_chief_name' => 'Carla M. Lim', 'budget_officer_name' => 'Dan P. Cruz', 'wage_order' => 'RB XI-25']);
});

it('opens a semester with the usual dates and the defaults carried over', function () {
    $this->get('/contracts/semesters')->assertOk()->assertSee('No semesters yet')->assertSee('Open a semester');

    $this->post('/contracts/semesters', ['year' => 2027, 'semester' => 1, 'template_id' => $this->template->id, 'premium_percent' => 15, 'wage_order' => 'RB XI-26'])->assertRedirect();
    $semester = ContractSemester::query()->sole();

    expect($semester->label)->toBe('1st Semester 2027')
        ->and($semester->term_start->toDateString())->toBe('2027-01-01')
        ->and($semester->term_end->toDateString())->toBe('2027-06-30')
        ->and($semester->wage_order)->toBe('RB XI-26');

    $this->post('/contracts/semesters', ['year' => 2027, 'semester' => 1])->assertSessionHasErrors('form');
    $this->get('/contracts/semesters')->assertOk()->assertSee('1st Semester 2027')->assertSee('Not yet contracted');
});

it('lists who is not yet contracted and issues them into the semester', function () {
    $semester = ContractSemester::query()->create([...ContractSemester::defaultsFor(2027, 1), 'template_id' => $this->template->id, 'wage_order' => 'RB XI-26', 'premium_percent' => 15]);
    $ana = semesterWorker(['last_name' => 'Abad', 'first_name' => 'Ana']);
    $ben = semesterWorker(['last_name' => 'Bautista', 'first_name' => 'Ben']);
    semesterWorker(['last_name' => 'Regular', 'first_name' => 'Rey', 'classification' => Classification::Regular]);

    $this->get("/contracts/semesters/{$semester->id}?tab=missing")->assertOk()->assertSee('Abad, Ana')->assertSee('Bautista, Ben')->assertDontSee('Regular, Rey');
    $this->get("/contracts/new?semester={$semester->id}")->assertOk()->assertSee('Issuing for')->assertSee('1st Semester 2027')->assertSee('RB XI-26')->assertSee('Abad, Ana');

    issueThroughReview(['template' => $this->template->id, 'semester' => $semester->id, 'issued_date' => '2026-12-17', 'term_start' => '2027-01-01', 'term_end' => '2027-06-30', 'grid' => json_encode([['selected' => true, ...semesterRow($ana)]])])
        ->assertRedirect();

    expect(Contract::query()->sole()->semester_id)->toBe($semester->id);
    $this->get("/contracts/semesters/{$semester->id}?tab=missing")->assertOk()->assertDontSee('Abad, Ana')->assertSee('Bautista, Ben');
    $this->get("/contracts/semesters/{$semester->id}")->assertOk()->assertSee('COS-2026-0001')->assertSee('Abad');
    $this->get("/employees/{$ana->id}")->assertOk()->assertSee('1st Semester 2027');
});

it('keeps contracts issued from a semester within its dates, and files the others by their start', function () {
    $semester = ContractSemester::query()->create(ContractSemester::defaultsFor(2027, 1));
    $worker = semesterWorker();
    $service = app(ContractService::class);

    expect(fn () => $service->issueMany($this->staff, $this->template->id, [semesterRow($worker, ['term_end' => '2027-07-31'])], '2026-12-17', $semester))
        ->toThrow(UserFacingException::class, 'dates must fall within 1st Semester 2027');

    $contract = $service->issue($this->staff, $this->template->id, $worker->id, semesterRow($worker, ['term_start' => '2027-07-01', 'term_end' => '2027-12-31']), '2026-12-17');

    expect($contract->semester->label)->toBe('2nd Semester 2027')
        ->and(ContractSemester::query()->count())->toBe(2);
});

it('closes a semester as a read-only archive that only a System Admin reopens', function () {
    $semester = ContractSemester::query()->create(ContractSemester::defaultsFor(2027, 1));
    $worker = semesterWorker();
    $contract = app(ContractService::class)->issueMany($this->staff, $this->template->id, [semesterRow($worker)], '2026-12-17', $semester)[0];

    $this->post("/contracts/semesters/{$semester->id}/close")->assertRedirect();
    expect($semester->fresh()->isClosed())->toBeTrue();

    expect(fn () => app(ContractService::class)->issueMany($this->staff, $this->template->id, [semesterRow(semesterWorker())], '2026-12-17', $semester->fresh()))
        ->toThrow(UserFacingException::class, 'is closed')
        ->and(fn () => app(ContractService::class)->issue($this->staff, $this->template->id, ($other = semesterWorker())->id, semesterRow($other, ['term_start' => '2027-02-01', 'term_end' => '2027-02-28']), '2026-12-17'))
        ->toThrow(UserFacingException::class, 'which is closed')
        ->and(fn () => app(ContractService::class)->void($contract->fresh(), 'Wrong wage'))
        ->toThrow(UserFacingException::class, 'is closed');

    $this->get("/contracts/semesters/{$semester->id}")->assertOk()->assertSee('read-only archive')->assertDontSee('Not yet contracted (');
    $this->post("/contracts/semesters/{$semester->id}/reopen")->assertForbidden();

    signIn($this->admin);
    $this->post("/contracts/semesters/{$semester->id}/reopen")->assertRedirect();
    expect($semester->fresh()->isClosed())->toBeFalse();
});

it('finds contracts by name, year and semester, and prints a semester in one go', function () {
    $first = ContractSemester::query()->create(ContractSemester::defaultsFor(2027, 1));
    $mati = Branch::factory()->create(['name' => 'Mati City Post Office']);
    $ana = semesterWorker(['last_name' => 'Abad', 'first_name' => 'Ana', 'station_id' => $mati->id]);
    $ben = semesterWorker(['last_name' => 'Bautista', 'first_name' => 'Ben']);
    $service = app(ContractService::class);
    $service->issueMany($this->staff, $this->template->id, [semesterRow($ana), semesterRow($ben)], '2026-12-17', $first);
    $service->issue($this->staff, $this->template->id, $ana->id, semesterRow($ana, ['term_start' => '2026-07-01', 'term_end' => '2026-12-31']), '2026-06-20');

    $this->get('/contracts?year=2027&semester=1')->assertOk()->assertSee('Bautista')->assertSee('1st Semester 2027')->assertDontSee('2nd Semester 2026');
    $this->get('/contracts?year=2026&semester=2&q=abad')->assertOk()->assertSee('2nd Semester 2026')->assertDontSee('Bautista');

    $this->get("/contracts/semesters/{$first->id}?branch={$mati->id}")->assertOk()->assertSee('Abad')->assertDontSee('Bautista');

    $print = $this->get("/contracts/semesters/{$first->id}/print")->assertOk();
    expect($print->headers->get('Content-Type'))->toBe('application/pdf')
        ->and($print->headers->get('Content-Disposition'))->toBe('inline; filename="1st-semester-2027.pdf"')
        ->and(preg_match_all('/\/Type\s*\/Page[^s]/', $print->getContent()))->toBeGreaterThanOrEqual(4);

    $branch = $this->get("/contracts/semesters/{$first->id}/print?branch={$mati->id}")->assertOk();
    expect(preg_match_all('/\/Type\s*\/Page[^s]/', $branch->getContent()))->toBeLessThan(preg_match_all('/\/Type\s*\/Page[^s]/', $print->getContent()));
});

it('places existing contracts in the semester their term starts in', function () {
    $worker = semesterWorker();
    $contract = app(ContractService::class)->issue($this->staff, $this->template->id, $worker->id, semesterRow($worker, ['term_start' => '2026-12-01', 'term_end' => '2027-05-31']), '2026-11-20');

    expect($contract->semester->label)->toBe('2nd Semester 2026');
});
