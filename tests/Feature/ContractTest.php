<?php

use App\Enums\Classification;
use App\Enums\ContractStatus;
use App\Enums\EmploymentStatus;
use App\Enums\Gender;
use App\Enums\Region;
use App\Exceptions\UserFacingException;
use App\Models\Branch;
use App\Models\BranchUnit;
use App\Models\Contract;
use App\Models\ContractScope;
use App\Models\ContractSetting;
use App\Models\ContractTemplate;
use App\Models\Employee;
use App\Models\PayChange;
use App\Models\User;
use App\Models\WageOrder;
use App\Services\ContractService;
use App\Services\ContractWordExporter;
use App\Services\PdfRenderer;
use App\Support\CertificateBlocks;
use App\Support\CertificateRenderer;
use App\Support\ContractBlocks;
use App\Support\DefaultContractTemplate;

function cosEmployee(array $attributes = []): Employee
{
    return Employee::factory()->create([
        'classification' => Classification::Cos,
        'employment_status' => EmploymentStatus::Active,
        'date_hired' => '2026-01-05',
        'position' => 'Mail Handler',
        'address' => '12 Sample St., Sample City',
        ...$attributes,
    ]);
}

/**
 * @return array<string, mixed>
 */
function contractRow(Employee $employee, array $overrides = []): array
{
    return [
        'employee' => $employee->id,
        'position' => 'Mail Handler',
        'office' => 'Sample Area Office',
        'place_of_service' => 'Sample City',
        'address' => '12 Sample St., Sample City',
        'term_start' => '2026-07-01',
        'term_end' => '2026-12-31',
        'daily_wage' => '450',
        'scope' => ContractScope::query()->where('key', 'letter-carrier')->value('id'),
        ...$overrides,
    ];
}

beforeEach(function () {
    $this->hr = User::factory()->create(['name' => 'Rita Santos']);
    signIn($this->hr);
    $this->travelTo('2026-06-20 10:00:00');
    $this->template = ContractTemplate::query()->firstOrFail();
    ContractSetting::current()->update(['area_director_name' => 'Ana R. Reyes', 'adfin_chief_name' => 'Ben T. Santos', 'hrm_chief_name' => 'Carla M. Lim', 'budget_officer_name' => 'Dan P. Cruz', 'wage_order' => 'RB XI-24 tranche 2']);
});

it('installs the standard contract with placeholders only', function () {
    expect($this->template->key)->toBe('contract-of-service')
        ->and(CertificateBlocks::unknownPlaceholders(DefaultContractTemplate::blocks(), ContractBlocks::fields()))->toBe([]);

    $json = json_encode($this->template->blocks);
    expect($json)->toContain('{{fullNameUpper}}')->toContain('{{remuneration}}')->toContain('{{scopeOfService}}')->toContain('{{hrmChief}}')
        ->not->toContain('CONCEPCION')->not->toContain('SUMUGAT');
});

it('issues a contract with the person, the wages and the officials merged in and frozen', function () {
    $employee = cosEmployee(['first_name' => 'Maylin', 'last_name' => 'Sample', 'gender' => Gender::Female]);

    $contract = app(ContractService::class)->issue($this->hr, $this->template->id, $employee->id, contractRow($employee, ['second_wage' => '470', 'second_wage_from' => '2026-10-01']), '2026-06-20');

    expect($contract->control_number)->toBe('COS-2026-0001')
        ->and($contract->status)->toBe(ContractStatus::Valid)
        ->and($contract->daily_wage_centavos)->toBe(45_000)
        ->and($contract->second_wage_centavos)->toBe(47_000)
        ->and($contract->premium_percent)->toBe(15);

    $text = json_encode($contract->content['blocks'], JSON_UNESCAPED_UNICODE);
    expect($text)->toContain('MAYLIN')->toContain('Four Hundred Fifty Pesos (₱ 450.00) from July 1, 2026 to September 30, 2026, effective October 1, 2026, the new minimum wage rate as per Wage Order No. RB XI-24 tranche 2 is Four Hundred Seventy Pesos (₱ 470.00) and Fifteen percent (15%) premium')
        ->toContain('6.1 Attends to the receiving, sorting')->toContain('Ana R. Reyes')
        ->not->toContain('{{');

    ContractSetting::current()->update(['area_director_name' => 'Someone Else']);
    ContractTemplate::query()->update(['blocks' => []]);
    expect(json_encode($contract->fresh()->content['blocks'], JSON_UNESCAPED_UNICODE))->toContain('Ana R. Reyes')->not->toContain('Someone Else');
});

it('numbers contracts in order and never reuses a number', function () {
    $service = app(ContractService::class);
    [$first, $second] = [cosEmployee(), cosEmployee()];

    $a = $service->issue($this->hr, $this->template->id, $first->id, contractRow($first), '2026-06-20');
    $b = $service->issue($this->hr, $this->template->id, $second->id, contractRow($second), '2026-06-20');
    $a->delete();
    $third = cosEmployee();
    $c = $service->issue($this->hr, $this->template->id, $third->id, contractRow($third), '2026-06-20');

    expect([$a->control_number, $b->control_number, $c->control_number])->toBe(['COS-2026-0001', 'COS-2026-0002', 'COS-2026-0003']);
});

it('issues a whole group together or none at all', function () {
    $service = app(ContractService::class);
    $people = [cosEmployee(), cosEmployee(), cosEmployee()];

    $issued = $service->issueMany($this->hr, $this->template->id, array_map(fn (Employee $employee): array => contractRow($employee), $people), '2026-06-20');
    expect($issued)->toHaveCount(3)->and(Contract::query()->count())->toBe(3);

    $others = [cosEmployee(), cosEmployee()];
    $rows = [contractRow($others[0]), contractRow($others[1], ['daily_wage' => 'abc'])];

    expect(fn () => $service->issueMany($this->hr, $this->template->id, $rows, '2026-06-20'))->toThrow(UserFacingException::class, 'wage');
    expect(Contract::query()->count())->toBe(3);
});

it('refuses overlapping valid contracts for the same worker', function () {
    $service = app(ContractService::class);
    $employee = cosEmployee();
    $service->issue($this->hr, $this->template->id, $employee->id, contractRow($employee), '2026-06-20');

    expect(fn () => $service->issue($this->hr, $this->template->id, $employee->id, contractRow($employee, ['term_start' => '2026-12-01', 'term_end' => '2027-05-31']), '2026-06-20'))
        ->toThrow(UserFacingException::class, 'already has contract COS-2026-0001');

    $service->issue($this->hr, $this->template->id, $employee->id, contractRow($employee, ['term_start' => '2027-01-01', 'term_end' => '2027-06-30']), '2026-06-20');
    expect(Contract::query()->count())->toBe(2);

    $twice = cosEmployee();
    expect(fn () => $service->issueMany($this->hr, $this->template->id, [contractRow($twice), contractRow($twice, ['term_start' => '2026-09-01'])], '2026-06-20'))
        ->toThrow(UserFacingException::class, 'listed twice');
});

it('lets a voided contract be replaced for the same dates', function () {
    $service = app(ContractService::class);
    $employee = cosEmployee();
    $contract = $service->issue($this->hr, $this->template->id, $employee->id, contractRow($employee), '2026-06-20');

    $service->void($contract, 'wrong wage');
    $service->issue($this->hr, $this->template->id, $employee->id, contractRow($employee, ['daily_wage' => '460']), '2026-06-20');

    expect($contract->fresh()->isVoid())->toBeTrue()->and(Contract::query()->where('status', 'Valid')->count())->toBe(1);
    expect(fn () => $service->void($contract->fresh(), 'again'))->toThrow(UserFacingException::class, 'already void');
});

it('validates the terms of each row', function (array $change, string $message) {
    $employee = cosEmployee();

    expect(fn () => app(ContractService::class)->issue($this->hr, $this->template->id, $employee->id, contractRow($employee, $change), '2026-06-20'))
        ->toThrow(UserFacingException::class, $message);
    expect(Contract::query()->count())->toBe(0);
})->with([
    'no dates' => [['term_start' => ''], 'start and end date'],
    'end before start' => [['term_end' => '2026-06-01'], 'ends before it starts'],
    'no position' => [['position' => ''], 'needs a position'],
    'no wage' => [['daily_wage' => ''], 'needs a daily wage'],
    'second wage without date' => [['second_wage' => '470'], 'no valid date'],
    'premium too high' => [['premium_percent' => 150], 'premium'],
]);

it('keeps issued contracts unchangeable apart from voiding', function () {
    $employee = cosEmployee();
    $contract = app(ContractService::class)->issue($this->hr, $this->template->id, $employee->id, contractRow($employee), '2026-06-20');

    expect(fn () => $contract->forceFill(['position' => 'Changed'])->save())->toThrow(UserFacingException::class, 'cannot be changed');
});

it('issues from the page, one contract or a group', function () {
    $people = [cosEmployee(), cosEmployee()];
    $grid = array_map(fn (Employee $employee): array => ['selected' => true, ...contractRow($employee)], $people);
    $grid[] = ['selected' => false, ...contractRow(cosEmployee())];

    $this->post('/contracts', ['template' => $this->template->id, 'issued_date' => '2026-06-20', 'term_start' => '2026-07-01', 'term_end' => '2026-12-31', 'grid' => json_encode($grid)])
        ->assertRedirect('/contracts/batch?ids='.urlencode('1,2'));

    expect(Contract::query()->count())->toBe(2);

    $solo = cosEmployee();
    $this->post('/contracts', ['template' => $this->template->id, 'issued_date' => '2026-06-20', 'term_start' => '2026-07-01', 'term_end' => '2026-12-31', 'grid' => json_encode([['selected' => true, ...contractRow($solo)]])])
        ->assertRedirect('/contracts/'.Contract::query()->latest('id')->value('id'));

    $this->post('/contracts', ['template' => $this->template->id, 'term_start' => '2026-07-01', 'term_end' => '2026-12-31', 'grid' => json_encode([])])->assertSessionHasErrors('form');
});

it('lists only active COS workers without an overlapping contract', function () {
    $free = cosEmployee(['last_name' => 'Freeworker', 'first_name' => 'Fay', 'middle_name' => null]);
    $has = cosEmployee(['last_name' => 'Hascontract', 'first_name' => 'Hal', 'middle_name' => null]);
    cosEmployee(['last_name' => 'Regularworker', 'first_name' => 'Rey', 'middle_name' => null, 'classification' => Classification::Regular]);
    cosEmployee(['last_name' => 'Goneworker', 'first_name' => 'Gil', 'middle_name' => null, 'employment_status' => EmploymentStatus::Resigned, 'last_day_of_service' => '2026-05-31']);
    app(ContractService::class)->issue($this->hr, $this->template->id, $has->id, contractRow($has), '2026-06-20');

    $names = collect(app(ContractService::class)->candidates('2026-08-01', '2026-08-31'))->pluck('full_name')->all();

    expect($names)->toBe(['Freeworker, Fay']);
    $this->get('/contracts/new?term_start=2026-08-01&term_end=2026-08-31')->assertOk()->assertSee('Freeworker, Fay')->assertDontSee('Hascontract')->assertDontSee('Regularworker');
    $this->get("/contracts/new?employee={$has->id}")->assertOk()->assertSee('Hascontract');
});

it('builds a Word file that opens and carries the contract text', function () {
    $employee = cosEmployee(['first_name' => 'Maylin', 'last_name' => 'Sample', 'gender' => Gender::Female]);
    $contract = app(ContractService::class)->issue($this->hr, $this->template->id, $employee->id, contractRow($employee), '2026-06-20');

    $bytes = app(ContractWordExporter::class)->render($contract);
    $path = tempnam(sys_get_temp_dir(), 'docx');
    file_put_contents($path, $bytes);
    $zip = new ZipArchive;

    expect($zip->open($path))->toBeTrue()
        ->and($zip->locateName('word/document.xml'))->not->toBeFalse()
        ->and($zip->locateName('word/header1.xml'))->not->toBeFalse();

    $document = $zip->getFromName('word/document.xml');
    $footer = $zip->getFromName('word/header1.xml');
    $zip->close();

    expect($document)->toContain('CONTRACT OF SERVICE')->toContain('MAYLIN')->toContain('Four Hundred Fifty Pesos')->toContain('A C K N O W L E D G E M E N T')->not->toContain('{{')
        ->and($footer)->toContain('Ben T. Santos')->toContain('Service Contractor')->toContain('Carla M. Lim')->toContain('w:textDirection w:val="btLr"')->toContain('w:tblpX');

    $response = $this->get("/contracts/{$contract->id}/docx")->assertOk();
    expect($response->headers->get('Content-Disposition'))->toContain('COS-2026-0001')->toContain('.docx')
        ->and(substr($response->getContent(), 0, 2))->toBe('PK');
});

it('escapes markup in names when building Word and PDF files', function () {
    $employee = cosEmployee(['last_name' => 'O<b>Brien & "Sons"', 'first_name' => 'Pat']);
    $contract = app(ContractService::class)->issue($this->hr, $this->template->id, $employee->id, contractRow($employee), '2026-06-20');

    $bytes = app(ContractWordExporter::class)->render($contract);
    $path = tempnam(sys_get_temp_dir(), 'docx');
    file_put_contents($path, $bytes);
    $zip = new ZipArchive;
    $zip->open($path);
    $xml = $zip->getFromName('word/document.xml');
    $zip->close();

    expect($xml)->toContain('O&lt;B&gt;BRIEN &amp;')->not->toContain('<B>BRIEN');
    $this->get("/contracts/{$contract->id}/pdf")->assertOk();
    $this->get("/contracts/{$contract->id}")->assertOk()->assertDontSee('<b>Brien', false);
});

it('serves the page, the print view and the PDF', function () {
    $employee = cosEmployee();
    $contract = app(ContractService::class)->issue($this->hr, $this->template->id, $employee->id, contractRow($employee), '2026-06-20');

    $this->get("/contracts/{$contract->id}")->assertOk()->assertSee('COS-2026-0001')->assertSee('CONTRACT OF SERVICE');
    $print = $this->get("/contracts/{$contract->id}/print")->assertOk();
    expect($print->headers->get('Content-Type'))->toBe('application/pdf')->and($print->headers->get('Content-Disposition'))->toStartWith('inline');
    $pdf = $this->get("/contracts/{$contract->id}/pdf")->assertOk();
    expect($pdf->headers->get('Content-Type'))->toBe('application/pdf')->and(substr($pdf->getContent(), 0, 4))->toBe('%PDF');
    expect($pdf->getContent())->toContain('Carlito-Regular');
});

it('downloads chosen contracts as a ZIP of Word or PDF files', function (string $format, string $extension) {
    $people = [cosEmployee(), cosEmployee()];
    $issued = app(ContractService::class)->issueMany($this->hr, $this->template->id, array_map(fn (Employee $employee): array => contractRow($employee), $people), '2026-06-20');

    $response = $this->post('/contracts/download', ['ids' => array_map(fn (Contract $contract): int => $contract->id, $issued), 'format' => $format])->assertOk();
    $path = tempnam(sys_get_temp_dir(), 'zip');
    file_put_contents($path, $response->streamedContent());
    $zip = new ZipArchive;
    $zip->open($path);

    expect($zip->numFiles)->toBe(2)->and($zip->getNameIndex(0))->toEndWith($extension);
    $this->post('/contracts/download', ['ids' => [], 'format' => $format])->assertRedirect('/contracts');
})->with([['docx', '.docx'], ['pdf', '.pdf']]);

it('voids a contract and lets only a system admin delete it', function () {
    $employee = cosEmployee();
    $contract = app(ContractService::class)->issue($this->hr, $this->template->id, $employee->id, contractRow($employee), '2026-06-20');

    $this->post("/contracts/{$contract->id}/void", ['reason' => ''])->assertSessionHasErrors('form');
    $this->post("/contracts/{$contract->id}/void", ['reason' => 'reissued'])->assertRedirect("/contracts/{$contract->id}");
    expect($contract->fresh()->isVoid())->toBeTrue();

    $this->delete("/contracts/{$contract->id}")->assertForbidden();
    signIn(User::factory()->systemAdmin()->create());
    $this->delete("/contracts/{$contract->id}")->assertRedirect('/contracts');
    expect(Contract::query()->count())->toBe(0);
});

it('stops the worker from being deleted while contracts exist', function () {
    $employee = cosEmployee();
    app(ContractService::class)->issue($this->hr, $this->template->id, $employee->id, contractRow($employee), '2026-06-20');

    expect($employee->deleteBlocker())->not->toBeNull();
});

it('shows contracts on the worker profile and counts those ending soon', function () {
    $employee = cosEmployee();
    app(ContractService::class)->issue($this->hr, $this->template->id, $employee->id, contractRow($employee, ['term_start' => '2026-06-01', 'term_end' => '2026-07-10']), '2026-06-20');

    $this->get("/employees/{$employee->id}")->assertOk()->assertSee('Contracts of service')->assertSee('COS-2026-0001');
    $this->get('/contracts')->assertOk()->assertSee('ends within 30 days', false)->assertSee('ends soon');
    $this->get('/contracts?ending=1')->assertOk()->assertSee('COS-2026-0001');
    $this->get('/contracts?q=nobody-here')->assertOk()->assertSee('No contracts match');
});

it('edits templates with the shared editor, including the new blocks', function () {
    $this->get("/contracts/templates/{$this->template->id}")->assertOk()->assertSee('Page footer')->assertSee('Page break')->assertSee('scopeOfService');

    $blocks = [...$this->template->blocks, ['id' => 'zz1', 'type' => 'pageBreak'], ['id' => 'zz2', 'type' => 'pageFooter', 'text' => 'Page of {{controlNumber}}', 'align' => 'right']];
    $this->put("/contracts/templates/{$this->template->id}", ['name' => 'Contract of Service', 'prefix' => 'cos', 'blocks' => json_encode($blocks), 'paper_size' => 'Legal', 'font' => 'sans', 'margin' => 'narrow', 'active' => '1'])->assertSessionHasNoErrors();

    $saved = $this->template->fresh();
    expect($saved->paper_size)->toBe('Legal')->and(collect($saved->blocks)->pluck('type'))->toContain('pageBreak', 'pageFooter');

    $bad = [...$blocks, ['id' => 'zz3', 'type' => 'paragraph', 'text' => 'Hello {{purpose}}', 'align' => 'left', 'size' => 'md', 'indent' => false]];
    $this->put("/contracts/templates/{$this->template->id}", ['name' => 'Contract of Service', 'prefix' => 'COS', 'blocks' => json_encode($bad)])->assertSessionHasErrors('form');
});

it('creates, duplicates, toggles and protects templates', function () {
    $this->post('/contracts/templates', ['name' => 'Contract – Driver'])->assertRedirect();
    $driver = ContractTemplate::query()->where('name', 'Contract – Driver')->firstOrFail();
    expect(collect($driver->blocks)->pluck('type')->all())->toBe(collect(DefaultContractTemplate::blocks())->pluck('type')->all());

    $this->post('/contracts/templates', ['name' => 'Contract – Driver'])->assertSessionHasErrors('form');
    $this->post("/contracts/templates/{$driver->id}/duplicate")->assertRedirect();
    expect(ContractTemplate::query()->where('name', 'Contract – Driver (copy)')->exists())->toBeTrue();

    $this->post("/contracts/templates/{$driver->id}/toggle");
    expect($driver->fresh()->active)->toBeFalse();
    expect(fn () => app(ContractService::class)->issue($this->hr, $driver->id, cosEmployee()->id, contractRow(cosEmployee()), '2026-06-20'))->toThrow(UserFacingException::class, 'inactive');

    $employee = cosEmployee();
    app(ContractService::class)->issue($this->hr, $this->template->id, $employee->id, contractRow($employee), '2026-06-20');
    $this->delete("/contracts/templates/{$this->template->id}")->assertRedirect('/contracts/templates');
    expect(ContractTemplate::query()->whereKey($this->template->id)->exists())->toBeTrue();
    $this->delete("/contracts/templates/{$driver->id}");
    expect(ContractTemplate::query()->whereKey($driver->id)->exists())->toBeFalse();
});

it('saves the officials and wage wording', function () {
    $this->put('/contracts/settings', ['area_director_name' => 'New Director', 'area_director_title' => 'Area Director', 'premium_percent' => '10', 'wage_order' => 'Order 7', 'default_place_of_service' => 'Somewhere'])->assertRedirect('/contracts/settings');

    expect(ContractSetting::current())->area_director_name->toBe('New Director')->premium_percent->toBe(10)->default_place_of_service->toBe('Somewhere');
    $this->put('/contracts/settings', ['premium_percent' => '500'])->assertSessionHasErrors('form');
    $this->get('/contracts/settings')->assertOk()->assertSee('New Director');
});

it('keeps contracts away from signed-out visitors', function () {
    auth()->logout();

    $this->get('/contracts')->assertRedirectContains('/login');
});

it('uses the chosen font in the Word file', function () {
    $this->template->update(['font' => 'georgia']);
    $employee = cosEmployee();
    $contract = app(ContractService::class)->issue($this->hr, $this->template->id, $employee->id, contractRow($employee), '2026-06-20');

    $path = tempnam(sys_get_temp_dir(), 'docx');
    file_put_contents($path, app(ContractWordExporter::class)->render($contract));
    $zip = new ZipArchive;
    $zip->open($path);
    $styles = $zip->getFromName('word/styles.xml');
    $zip->close();

    expect($styles)->toContain('Georgia');
});

it('installs the 27 scopes of service, with no names of people', function () {
    expect(ContractScope::query()->count())->toBe(27)
        ->and(ContractScope::query()->where('key', 'letter-carrier')->sole()->items)->toHaveCount(9)
        ->and(ContractScope::query()->where('key', 'counter-teller')->sole()->items)->toHaveCount(10);

    $this->get('/contracts/scopes')->assertOk()->assertSee('Letter Carrier')->assertSee('Budget Clerk')->assertSee('MOSS Staff');
});

it('puts the chosen scope into the contract and freezes it', function () {
    $employee = cosEmployee();
    $scope = ContractScope::query()->where('key', 'budget-clerk')->sole();

    $contract = app(ContractService::class)->issue($this->hr, $this->template->id, $employee->id, contractRow($employee, ['scope' => $scope->id]), '2026-06-20');
    $text = json_encode($contract->content['blocks'], JSON_UNESCAPED_UNICODE);

    expect($contract->contract_scope_id)->toBe($scope->id)
        ->and($text)->toContain('6.1 Processing of all claims')->toContain('6.4 Performs other duties')->not->toContain('6.5 ');

    $scope->update(['items' => ['Changed later.']]);
    $scope->delete();

    expect(json_encode($contract->fresh()->content['blocks'], JSON_UNESCAPED_UNICODE))->toContain('6.1 Processing of all claims');
});

it('refuses a contract with no scope, and uses the shared one for rows without their own', function () {
    $employee = cosEmployee();

    expect(fn () => app(ContractService::class)->issue($this->hr, $this->template->id, $employee->id, contractRow($employee, ['scope' => null]), '2026-06-20'))
        ->toThrow(UserFacingException::class, 'needs a scope of service');

    $scope = ContractScope::query()->where('key', 'driver-courier')->sole();
    $this->post('/contracts', ['template' => $this->template->id, 'issued_date' => '2026-06-20', 'term_start' => '2026-07-01', 'term_end' => '2026-12-31', 'scope' => $scope->id, 'grid' => json_encode([['selected' => true, ...contractRow($employee, ['scope' => ''])]])])->assertSessionHasNoErrors();

    expect(Contract::query()->sole()->contract_scope_id)->toBe($scope->id);
});

it('suggests the scope, office and supervisor that match the position', function () {
    $scope = ContractScope::query()->where('key', 'budget-clerk')->sole();
    $defaults = app(ContractService::class)->defaults(cosEmployee(['position' => 'Budget Clerk']), ContractSetting::current());

    expect($defaults['scope'])->toBe($scope->id)
        ->and($defaults['office'])->toBe($scope->office)
        ->and($defaults['place_of_service'])->toBe($scope->place_of_service);

    $this->get('/contracts/new?term_start=2027-01-01&term_end=2027-06-30')->assertOk()->assertSee('Budget Clerk')->assertSee('Choose in each row');
});

it('writes one rate with its premium when the wage does not change', function () {
    $employee = cosEmployee();
    $contract = app(ContractService::class)->issue($this->hr, $this->template->id, $employee->id, contractRow($employee, ['daily_wage' => '460']), '2026-06-20');

    expect(json_encode($contract->content['blocks'], JSON_UNESCAPED_UNICODE))->toContain('fixed daily wage of **Four Hundred Sixty Pesos (₱ 460.00) and Fifteen percent (15%) premium** in Philippine Currency');
});

it('edits, adds, duplicates and deletes scopes', function () {
    $scope = ContractScope::query()->where('key', 'budget-clerk')->sole();

    $this->get("/contracts/scopes/{$scope->id}")->assertOk()->assertSee('Processing of all claims');
    $this->put("/contracts/scopes/{$scope->id}", ['name' => 'Budget Clerk', 'items' => "First duty;\n\n  Second duty.  ", 'active' => '1'])->assertRedirect('/contracts/scopes');
    expect($scope->fresh()->items)->toBe(['First duty;', 'Second duty.']);

    $this->post('/contracts/scopes', ['name' => 'Budget Clerk', 'items' => 'x'])->assertSessionHasErrors('name');
    $this->post('/contracts/scopes', ['name' => 'Mail Runner', 'items' => ''])->assertSessionHasErrors('items');
    $this->post('/contracts/scopes', ['name' => 'Mail Runner', 'items' => 'Runs mail.', 'active' => '1'])->assertRedirect('/contracts/scopes');
    $this->post("/contracts/scopes/{$scope->id}/duplicate")->assertRedirect();
    expect(ContractScope::query()->where('name', 'Budget Clerk (copy)')->exists())->toBeTrue();

    $this->delete("/contracts/scopes/{$scope->id}")->assertRedirect('/contracts/scopes');
    expect(ContractScope::query()->whereKey($scope->id)->exists())->toBeFalse();
});

it('prints on 8.5 by 13 paper with the office margins and the names up the left margin', function () {
    $employee = cosEmployee();
    $contract = app(ContractService::class)->issue($this->hr, $this->template->id, $employee->id, contractRow($employee), '2026-06-20');

    expect($contract->content['paperSize'])->toBe('Folio')->and($contract->content['margin'])->toBe('office');
    $this->get("/contracts/{$contract->id}")->assertOk()->assertSee('cert-sidenames', false);

    $pdf = CertificateRenderer::html($contract->content['blocks'], ['companyName' => 'x', 'font' => 'calibri', 'pdf' => true]);

    expect(substr_count($pdf, 'cert-side-pdf'))->toBe(4)->and($pdf)->not->toContain('cert-sidenames')
        ->and(CertificateRenderer::html($contract->content['blocks'], ['companyName' => 'x', 'font' => 'calibri', 'pdf' => true, 'sideNamesOnCanvas' => true]))->not->toContain('cert-side-pdf');

    $document = app(PdfRenderer::class)->contract($contract);
    expect(substr($document, 0, 4))->toBe('%PDF')->and(preg_match_all('/\/Type\s*\/Page[^s]/', $document))->toBe(3);
});

it('hangs clause numbers and underlines text like the office contract', function () {
    $employee = cosEmployee();
    $contract = app(ContractService::class)->issue($this->hr, $this->template->id, $employee->id, contractRow($employee), '2026-06-20');
    $html = CertificateRenderer::html($contract->content['blocks'], ['companyName' => 'x', 'font' => 'calibri']);

    expect($html)->toContain('<span class="cert-n cert-n1">1.</span>')->toContain('<span class="cert-n cert-n2">6.1</span>')->toContain('<span class="cert-n cert-n2">10.11</span>')
        ->toContain('cert-li-inset')->toContain('<strong><u>')->toContain('cert-gap')->not->toContain('<u>_')
        ->and($html)->toContain('<u>July 01, 2026 up to December 31, 2026,</u>');
});

it('widens only the left column of a wide signatory row, so the right-hand signers line up near the margin', function () {
    $block = ['type' => 'signatory', 'align' => 'left', 'line' => false, 'spread' => 'wide', 'signers' => [
        ['label' => '', 'name' => 'Ana R. Reyes', 'title' => 'Acting Area Director'],
        ['label' => '', 'name' => 'Maylin Sample', 'title' => 'Service Contractor'],
    ]];

    $pdf = CertificateRenderer::html([$block], ['companyName' => 'PHLPost', 'font' => 'calibri', 'pdf' => true]);

    expect(substr_count($pdf, 'cert-sig-cell cert-sig-wide'))->toBe(1)
        ->and($pdf)->toMatch('/cert-sig-cell cert-sig-wide">.*Ana R\. Reyes.*<td class="cert-sig-cell">.*Maylin Sample/s')
        ->and(CertificateRenderer::html([$block], ['companyName' => 'PHLPost', 'font' => 'calibri']))->toContain('cert-signatory cert-left cert-sig-wide cert-sig-plain');
});

it('names the Area Director without credentials in the body, and with them where the contract is signed', function () {
    ContractSetting::current()->update(['area_director_name' => 'Bruce S. Concepcion, CSE, CSP', 'area_director_title' => 'Acting Area Director']);
    $employee = cosEmployee();

    $contract = app(ContractService::class)->issue($this->hr, $this->template->id, $employee->id, contractRow($employee), '2026-06-20');
    $text = json_encode($contract->content['blocks']);

    expect($text)->toContain('duly represented herewith by Acting Area Director, **~~BRUCE S. CONCEPCION~~**')
        ->toContain('personally came and appeared, **~~BRUCE S. CONCEPCION~~**, in')
        ->toContain('"name":"Bruce S. Concepcion, CSE, CSP"')
        ->and(ContractBlocks::withoutCredentials('Juan D. Cruz, Jr., CPA'))->toBe('Juan D. Cruz, Jr.')
        ->and(ContractBlocks::withoutCredentials('Ana R. Reyes'))->toBe('Ana R. Reyes');
});

it('offers each worker the minimum wage of their region on the start date, unless they are paid more', function () {
    $gensan = Branch::factory()->create(['region' => Region::RegionXii]);
    $cotabato = Branch::factory()->create(['region' => Region::Barmm, 'wage_area' => 'Cotabato City']);
    WageOrder::factory()->create(['region' => Region::RegionXii, 'order_number' => 'RB XII-25', 'daily_rate_centavos' => 46_000, 'effective_on' => '2025-12-15']);
    WageOrder::factory()->create(['region' => Region::RegionXii, 'order_number' => 'XII-26 (2nd tranche)', 'daily_rate_centavos' => 50_100, 'effective_on' => '2027-01-01']);
    WageOrder::factory()->create(['region' => Region::Barmm, 'area' => 'Cotabato City', 'order_number' => 'BARMM-05', 'daily_rate_centavos' => 46_100, 'effective_on' => '2026-12-01']);
    $new = cosEmployee(['last_name' => 'Newworker', 'region' => null, 'station_id' => $gensan->id]);
    $paidMore = cosEmployee(['last_name' => 'Paidmore', 'region' => null, 'station_id' => $gensan->id]);
    PayChange::factory()->create(['employee_id' => $paidMore->id, 'effective_on' => '2026-01-01', 'amount_centavos' => 52_000]);
    $barmm = cosEmployee(['last_name' => 'Cityworker', 'region' => null, 'station_id' => $cotabato->id]);
    $service = app(ContractService::class);
    $settings = ContractSetting::current();

    expect($service->defaults($new, $settings, '2027-01-01', '2027-06-30'))->toMatchArray(['daily_wage' => '501.00', 'wage_order' => 'XII-26 (2nd tranche)', 'wage_key' => 'Region XII|', 'wage_source' => 'Regional minimum · XII-26 (2nd tranche)'])
        ->and($service->defaults($new, $settings, '2026-07-01', '2026-12-31')['daily_wage'])->toBe('460.00')
        ->and($service->defaults($paidMore, $settings, '2026-07-01', '2026-12-31'))->toMatchArray(['daily_wage' => '520.00', 'wage_order' => '', 'wage_source' => 'Pay history (above the minimum)'])
        ->and($service->defaults($barmm, $settings, '2027-01-01', '2027-06-30'))->toMatchArray(['daily_wage' => '461.00', 'wage_key' => 'BARMM|Cotabato City'])
        ->and(array_keys($service->wageRates('2027-01-01')))->toBe(['BARMM|Cotabato City', 'Region XII|']);

    $this->get('/contracts/new?term_start=2027-01-01&term_end=2027-06-30')->assertOk()
        ->assertSee('Wage region')->assertSee('BARMM · Cotabato City — ₱461.00')->assertSee('Regional minimum · XII-26 (2nd tranche)');

    $this->post('/contracts', ['template' => $this->template->id, 'issued_date' => '2026-12-17', 'term_start' => '2027-01-01', 'term_end' => '2027-06-30', 'wage_order' => 'RB XI-24', 'grid' => json_encode([
        ['selected' => true, ...contractRow($new, ['term_start' => '2027-01-01', 'term_end' => '2027-06-30', 'daily_wage' => '501.00', 'wage_order' => 'XII-26 (2nd tranche)'])],
        ['selected' => true, ...contractRow($paidMore, ['term_start' => '2027-01-01', 'term_end' => '2027-06-30', 'daily_wage' => '520.00', 'wage_order' => ''])],
    ])])->assertRedirect();

    expect(Contract::query()->where('employee_id', $new->id)->sole())->toMatchArray(['daily_wage_centavos' => 50_100, 'wage_order' => 'XII-26 (2nd tranche)'])
        ->and(Contract::query()->where('employee_id', $paidMore->id)->sole()->wage_order)->toBe('RB XI-24');
});

it('puts the worker under the Postmaster of their branch, rendering services at their station', function () {
    $tagum = Branch::factory()->create(['name' => 'Tagum City Post Office']);
    $midsayap = Branch::factory()->create(['name' => 'Midsayap Post Office']);
    $pigcawayan = BranchUnit::factory()->create(['branch_id' => $midsayap->id, 'name' => 'Pigcawayan Post Office']);
    $section = BranchUnit::factory()->create(['branch_id' => $tagum->id, 'name' => 'Mail Section']);
    $settings = ContractSetting::current();
    $service = app(ContractService::class);
    $plain = ContractScope::query()->create(['name' => 'Plain Carrier', 'position' => 'Plain Carrier', 'items' => ['Delivers mail.'], 'active' => true]);

    expect($service->defaults(cosEmployee(['position' => 'Plain Carrier', 'station_id' => $tagum->id]), $settings)['place_of_service'])->toBe('Postmaster of Tagum City Post Office')
        ->and($service->defaults(cosEmployee(['position' => 'Plain Carrier', 'station_id' => $midsayap->id, 'unit_id' => $pigcawayan->id]), $settings)['place_of_service'])->toBe('Postmaster of Midsayap Post Office')
        ->and($service->defaults(cosEmployee(['position' => 'Plain Carrier', 'station_id' => $tagum->id, 'unit_id' => $section->id]), $settings)['place_of_service'])->toBe('Postmaster of Tagum City Post Office')
        ->and(ContractService::supervisor('Chief, HRM Section, Administrative and Finance Division'))->toBe('Chief, HRM Section, Administrative and Finance Division')
        ->and(ContractService::supervisor('Postmaster of Tagum City Post Office'))->toBe('Postmaster of Tagum City Post Office');

    $cotabato = Branch::factory()->create(['name' => 'Cotabato City Post Office']);
    $dos = BranchUnit::factory()->create(['branch_id' => $cotabato->id, 'name' => 'Datu Odin Sinsuat Post Office']);
    $atDos = $service->defaults(cosEmployee(['position' => 'Plain Carrier', 'station_id' => $cotabato->id, 'unit_id' => $dos->id]), $settings);

    expect($atDos)->toMatchArray(['place_of_service' => 'Postmaster of Cotabato City Post Office', 'office' => 'Datu Odin Sinsuat Post Office'])
        ->and($service->defaults(cosEmployee(['position' => 'Plain Carrier', 'station_id' => $tagum->id, 'unit_id' => $section->id]), $settings)['office'])->toBe('Mail Section, Tagum City Post Office')
        ->and($service->defaults(cosEmployee(['position' => 'Plain Carrier', 'station_id' => $tagum->id]), $settings)['office'])->toBe('Tagum City Post Office');

    $employee = cosEmployee(['station_id' => $tagum->id]);
    $contract = app(ContractService::class)->issue($this->hr, $this->template->id, $employee->id, contractRow($employee, ['place_of_service' => 'Tagum City Post Office', 'scope' => $plain->id]), '2026-06-20');

    expect($contract->place_of_service)->toBe('Postmaster of Tagum City Post Office')
        ->and(json_encode($contract->content['blocks']))->toContain('under the direct control and supervision of the **Postmaster of Tagum City Post Office**');
});

it('counts a wage order from the first week of the term, and a later tranche as the second wage', function () {
    $tandag = Branch::factory()->create(['name' => 'Tandag City Post Office', 'region' => Region::RegionXiii]);
    WageOrder::factory()->create(['region' => Region::RegionXiii, 'order_number' => null, 'daily_rate_centavos' => 47_500, 'effective_on' => '2026-05-01']);
    WageOrder::factory()->create(['region' => Region::RegionXiii, 'order_number' => 'RXIII-21', 'daily_rate_centavos' => 49_800, 'effective_on' => '2027-01-04']);
    WageOrder::factory()->create(['region' => Region::RegionXiii, 'order_number' => 'RXIII-21', 'daily_rate_centavos' => 51_800, 'effective_on' => '2027-05-01']);
    $worker = cosEmployee(['region' => null, 'station_id' => $tandag->id]);
    PayChange::factory()->create(['employee_id' => $worker->id, 'effective_on' => '2026-05-01', 'amount_centavos' => 47_500]);
    PayChange::factory()->create(['employee_id' => $worker->id, 'effective_on' => '2027-01-04', 'amount_centavos' => 49_800]);
    $service = app(ContractService::class);

    expect($service->defaults($worker, ContractSetting::current(), '2027-01-01', '2027-06-30'))->toMatchArray([
        'daily_wage' => '498.00', 'second_wage' => '518.00', 'second_wage_from' => '2027-05-01', 'wage_order' => 'RXIII-21',
        'wage_source' => 'Regional minimum · RXIII-21 → ₱518.00 from May 1, 2027',
    ])
        ->and($service->wageRates('2027-01-01', '2027-06-30')['Region XIII|'])->toMatchArray(['centavos' => 49_800, 'second_centavos' => 51_800, 'second_from' => '2027-05-01']);

    $this->post('/contracts', ['template' => $this->template->id, 'issued_date' => '2026-12-22', 'term_start' => '2027-01-01', 'term_end' => '2027-06-30', 'grid' => json_encode([
        ['selected' => true, ...contractRow($worker, ['term_start' => '2027-01-01', 'term_end' => '2027-06-30', 'daily_wage' => '498.00', 'wage_order' => 'RXIII-21', 'second_wage' => '518.00', 'second_wage_from' => '2027-05-01'])],
    ])])->assertRedirect();

    $contract = Contract::query()->sole();

    expect($contract)->toMatchArray(['daily_wage_centavos' => 49_800, 'second_wage_centavos' => 51_800, 'wage_order' => 'RXIII-21'])
        ->and($contract->second_wage_from->toDateString())->toBe('2027-05-01')
        ->and(json_encode($contract->content['blocks'], JSON_UNESCAPED_UNICODE))->toContain('(₱ 498.00) from January 4, 2027 to April 30, 2027, effective May 1, 2027, the new minimum wage rate as per Wage Order No. RXIII-21 is Five Hundred Eighteen Pesos (₱ 518.00)');
});
