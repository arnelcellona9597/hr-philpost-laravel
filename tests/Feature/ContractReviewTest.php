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

function reviewWorker(string $lastName, array $attributes = []): Employee
{
    return Employee::factory()->create(['classification' => Classification::Cos, 'employment_status' => EmploymentStatus::Active, 'last_name' => $lastName, 'first_name' => 'Test', 'middle_name' => null, 'extension' => null, 'position' => 'Letter Carrier', 'date_hired' => '2026-01-05', ...$attributes]);
}

/**
 * Send the ticked rows to the review and return the review's address.
 */
function openReview(array $rows, array $extra = []): string
{
    $response = test()->post('/contracts/review', ['template' => test()->template->id, 'semester' => test()->semester->id, 'issued_date' => '2026-12-22', 'term_start' => '2027-01-01', 'term_end' => '2027-06-30', 'grid' => json_encode($rows), ...$extra]);
    $location = (string) $response->headers->get('Location');
    expect($location)->toMatch('#/contracts/review/[A-Za-z0-9]{32}$#');

    return parse_url($location, PHP_URL_PATH);
}

beforeEach(function () {
    signIn($this->hr = User::factory()->create());
    $this->travelTo('2026-12-22 10:00:00');
    $this->template = ContractTemplate::query()->firstOrFail();
    $this->semester = ContractSemester::query()->create([...ContractSemester::defaultsFor(2027, 1), 'template_id' => $this->template->id]);
    ContractSetting::current()->update(['area_director_name' => 'Ana R. Reyes', 'adfin_chief_name' => 'Ben T. Santos', 'hrm_chief_name' => 'Carla M. Lim', 'budget_officer_name' => 'Dan P. Cruz']);
    $this->carriers = ContractScope::query()->where('key', 'letter-carrier')->firstOrFail();
    $this->row = fn (Employee $employee, array $overrides = []): array => ['selected' => true, 'employee' => $employee->id, 'position' => 'Letter Carrier', 'office' => 'Area Office', 'place_of_service' => 'Postmaster of Tagum City Post Office', 'address' => 'Sample St.', 'daily_wage' => '540', 'wage_order' => 'RB XI-24', 'scope' => $this->carriers->id, ...$overrides];
});

it('issues nothing until the review is confirmed', function () {
    $ana = reviewWorker('Abad');
    $review = openReview([($this->row)($ana)]);

    expect(Contract::query()->count())->toBe(0);
    $this->get($review)->assertOk()->assertSee('Abad, Test')->assertSee('Letter Carrier')->assertSee('Jan 1, 2027')->assertSee('6 mos')->assertSee('1st Semester 2027')->assertSee('₱540.00')->assertSee('Confirm and issue 1 contract');

    $preview = $this->get($review.'/preview')->assertOk();
    expect($preview->headers->get('Content-Type'))->toBe('application/pdf')
        ->and(Contract::query()->count())->toBe(0);

    $token = basename($review);
    $this->post('/contracts', ['token' => $token])->assertRedirect($review);
    expect(Contract::query()->count())->toBe(0);

    $this->post('/contracts', ['token' => $token, 'confirmed' => '1'])->assertRedirect('/contracts/'.Contract::query()->sole()->id);
    expect(Contract::query()->sole()->control_number)->toBe('COS-2026-0001');

    // A confirmed review cannot be issued twice.
    $this->post('/contracts', ['token' => $token, 'confirmed' => '1'])->assertRedirect('/contracts/new');
    expect(Contract::query()->count())->toBe(1);
});

it('blocks a batch with missing details or a duplicate contract, and lets a worker be removed', function () {
    $ana = reviewWorker('Abad');
    $ben = reviewWorker('Bautista');
    $review = openReview([($this->row)($ana), ($this->row)($ben, ['address' => '']), ($this->row)($ana)]);

    $this->get($review)->assertOk()->assertSee('needs an address.')->assertSee('is listed twice with overlapping dates.')->assertSee('Cannot be issued')->assertDontSee('I have reviewed');
    $this->post('/contracts', ['token' => basename($review), 'confirmed' => '1'])->assertRedirect($review);
    expect(Contract::query()->count())->toBe(0);

    $this->post($review.'/remove', ['index' => 2])->assertRedirect($review);
    $this->post($review.'/remove', ['index' => 1])->assertRedirect($review);
    $this->get($review)->assertOk()->assertSee('Bautista, Test was removed')->assertDontSee('needs an address.')->assertSee('Confirm and issue 1 contract');
});

it('warns about a wage below the regional minimum without blocking it', function () {
    $ana = reviewWorker('Abad', ['employee_id' => 'TEMP-0001']);
    $review = openReview([($this->row)($ana, ['daily_wage' => '100'])]);

    $this->get($review)->assertOk()->assertSee('temporary employee ID')->assertSee('To check')->assertSee('Confirm and issue 1 contract');
});

it('goes back to the issue screen with the reviewed workers and details', function () {
    $ana = reviewWorker('Abad');
    $ben = reviewWorker('Bautista');
    $review = openReview([($this->row)($ana, ['address' => 'Typed Address 9'])]);

    $edit = $this->get($review.'/edit');
    $edit->assertRedirectContains('/contracts/new');
    $this->get($edit->headers->get('Location'))->assertOk()->assertSee('Typed Address 9')->assertSee('Bautista, Test')->assertSee('Review contracts');
});

it('keeps a review to the person who made it', function () {
    $review = openReview([($this->row)(reviewWorker('Abad'))]);

    signIn(User::factory()->create());
    $this->get($review)->assertRedirect('/contracts/new');
    $this->post('/contracts', ['token' => basename($review), 'confirmed' => '1'])->assertRedirect('/contracts/new');
    expect(Contract::query()->count())->toBe(0);
});
