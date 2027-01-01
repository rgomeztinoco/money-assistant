<?php

use App\Actions\Debts\RecordDebtEntry;
use App\DebtEntryKind;
use App\Models\Debt;
use App\Models\StatementImport;
use App\Models\StatementMovement;
use App\Models\Transaction;
use App\Models\User;
use App\MovementDirection;
use App\TransactionKind;
use App\TransferPurpose;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Tests\SyntheticPdf;

beforeEach(function () {
    config(['inertia.ssr.enabled' => false]);
    [$this->browserApplication, $this->browserApplicationUrl] = startBrowserApplication();
});

afterEach(function () {
    $this->browserApplication->stop();
});

test('the owner reviews the full statement with automatic matches and confirms the import', function () {
    $owner = User::factory()->create();
    $pdf = SyntheticPdf::fromText((string) file_get_contents(
        base_path('tests/Fixtures/Statements/interbank.txt'),
    ));

    $page = visit($this->browserApplicationUrl.'/login');
    $page
        ->type('#email', $owner->email)
        ->type('#password', 'password')
        ->click('[data-test="login-button"]')
        ->assertPathIs('/')
        ->assertSee('Import a recent statement first')
        ->click('Import a recent statement')
        ->assertPathIs('/statement-imports/create');
    $recordedTransaction = Transaction::factory()->for($owner, 'owner')->create([
        'occurred_on' => '2026-01-20',
        'amount_minor' => 2000,
        'currency' => 'PEN',
        'kind' => TransactionKind::Spending,
        'direction' => MovementDirection::Debit,
        'description' => 'Grocery',
        'instrument_label' => 'Interbank Amex',
        'instrument_last_four' => '1234',
    ]);
    selectPdfInBrowser($page, '#preview-statement', $pdf);
    expect($page->script("document.querySelector('#preview-statement').files.length"))->toBe(1);
    $page->press('Upload and check');
    $page
        ->assertSee('INTERBANK')
        ->assertSee('Reconciled')
        ->assertSee('Reconciliation')
        ->assertDontSee('Minimum payment')
        ->assertSee('1 unresolved')
        ->assertSee('Proposed movements')
        ->assertSee('Affect Net Spending')
        ->assertSee('Outside Net Spending')
        ->assertSee('Unresolved')
        ->assertSee('Grocery')
        ->assertSee('20 Jan 2026')
        ->assertDontSee('2026-01-20')
        ->assertButtonDisabled('Confirm import');
    expect($page->value('select[aria-label="Classification for Mercado Pago"]'))
        ->toBe('needs_classification')
        ->and($page->script("document.querySelector('[data-test=statement-movement-status-0] [aria-label=\"Needs classification\"]') !== null"))
        ->toBeTrue()
        ->and($page->script("document.querySelector('[data-test=statement-movement-status-0]').closest('td').cellIndex === document.querySelector('[data-test=statement-movement-date-0]').closest('td').cellIndex"))
        ->toBeTrue()
        ->and($page->script("Array.from(document.querySelectorAll('[data-test=statement-movements] thead th')).every((heading) => heading.textContent.trim() !== 'Status')"))
        ->toBeTrue()
        ->and($page->script("document.querySelector('[data-test=statement-movement-0]').classList.contains('bg-destructive/5')"))
        ->toBeTrue()
        ->and($page->script("document.querySelector('[data-test=statement-movements] table') !== null"))
        ->toBeTrue()
        ->and($page->script("document.querySelectorAll('[data-test=statement-movements] tbody tr').length"))
        ->toBe(6)
        ->and($page->script("document.querySelector('[data-test=statement-movements]').textContent.includes('Statement Movement 1')"))
        ->toBeFalse()
        ->and($page->script("document.querySelector('#instrument-label').closest('[data-slot=card]').querySelector('button[type=submit]') !== null"))
        ->toBeTrue()
        ->and($page->script("document.querySelectorAll('[data-test=statement-import-overview] [data-slot=card]').length"))
        ->toBe(1)
        ->and($page->script("document.querySelector('[data-test=statement-import-totals]').children.length"))
        ->toBe(4)
        ->and($page->script("document.querySelector('[data-test=statement-import-totals]').classList.contains('divide-x') && document.querySelector('[data-test=statement-import-totals]').classList.contains('bg-muted/50')"))
        ->toBeTrue()
        ->and($page->script("Math.abs(document.querySelector('[data-test=statement-import-overview]').getBoundingClientRect().height - document.querySelector('[data-test=statement-movements-column]').getBoundingClientRect().height) <= 1"))
        ->toBeTrue()
        ->and($page->script("document.querySelector('[data-slot=tabs-list]') === null"))
        ->toBeTrue()
        ->and($page->value('#movement-2-resolution'))
        ->toBe("link:{$recordedTransaction->id}")
        ->and($page->script("document.querySelector('#movement-2-resolution').selectedOptions[0].textContent"))
        ->toBe('Grocery')
        ->and($page->script("document.querySelector('[data-test=statement-movements]').textContent.includes('Low-confidence match')"))
        ->toBeFalse();
    $page
        ->hover('[data-test=statement-movement-status-0] [data-status=needs_transaction]')
        ->assertSee('The available evidence is not strong enough to link automatically.');
    $page
        ->select('#movement-2-resolution', 'create')
        ->select('#movement-2-resolution', "link:{$recordedTransaction->id}");
    expect($page->script("document.querySelector('#preview-statement').files.length"))->toBe(1);

    $page->select(
        'select[aria-label="Classification for Mercado Pago"]',
        'transfer',
    );
    $page
        ->assertSee('0 unresolved')
        ->assertButtonEnabled('Confirm import');
    expect($page->script("document.querySelectorAll('[data-test=statement-movements] tbody tr').length"))
        ->toBe(6)
        ->and($page->script("document.querySelector('[data-test=statement-movement-status-0] [aria-label=\"Will be added\"]') !== null"))
        ->toBeTrue()
        ->and($page->script("document.querySelector('[data-test=statement-movement-status-0] [aria-label=\"Outside Net Spending\"]') !== null"))
        ->toBeTrue()
        ->and($page->script("document.querySelector('[data-test=statement-movement-0]').classList.contains('bg-destructive/5')"))
        ->toBeFalse()
        ->and($page->script("new Set(Array.from(document.querySelectorAll('[data-status=created]'), (badge) => badge.className)).size"))
        ->toBe(1)
        ->and($page->script("document.querySelectorAll('[data-status=created]').length > 1"))
        ->toBeTrue();
    $page
        ->click('[data-test="statement-movement-0"] button')
        ->assertVisible('#movement-0-description');
    expect($page->value('#movement-0-description'))->toBe('Mercado Pago');
    $page->press('Close');
    expect($page->script("document.querySelector('#preview-statement').files.length"))->toBe(1);
    $page
        ->press('Confirm import')
        ->wait(1);

    expect($page->script("document.querySelector('[data-slot=alert]')?.textContent.trim() ?? ''"))->toBe('');
    expect($page->script('window.location.pathname'))->not->toBe('/statement-imports/create');
    $page
        ->assertPathBeginsWith('/statement-imports/')
        ->assertSee('Statement Import')
        ->assertSee('21 Jan – 20 Feb 2026')
        ->assertDontSee('2026-01-20')
        ->assertNoJavaScriptErrors()
        ->assertNoConsoleLogs();

    expect(StatementImport::query()->count())->toBe(1)
        ->and(StatementMovement::query()->count())->toBe(6)
        ->and(StatementMovement::query()->where('resolution', 'linked')->count())->toBe(1)
        ->and(StatementMovement::query()->whereNull('transaction_id')->count())->toBe(0)
        ->and(Transaction::query()->count())->toBe(6)
        ->and($recordedTransaction->fresh()->statementMovement)->not->toBeNull();
});

test('the owner can confirm more than 110 statement movements without losing fields', function () {
    $owner = User::factory()->create();
    $statement = str_replace(
        ['06-Feb Single PEN amount         5.00', 'SUBTOTAL                        25.00 10.00', '= 27.00 10.00'],
        [str_repeat("06-Feb Single PEN amount         5.00\n", 107), 'SUBTOTAL                        555.00 10.00', '= 557.00 10.00'],
        (string) file_get_contents(base_path('tests/Fixtures/Statements/interbank.txt')),
    );

    $page = visit($this->browserApplicationUrl.'/login');
    $page->type('#email', $owner->email)->type('#password', 'password')
        ->click('[data-test="login-button"]')->assertPathIs('/')
        ->assertPresent('[data-test="home-context-bar"]')
        ->navigate($this->browserApplicationUrl.'/statement-imports/create');
    selectPdfInBrowser($page, '#preview-statement', SyntheticPdf::fromText($statement));

    $page->press('Upload and check')
        ->assertSee('Reconciled')
        ->select('select[aria-label="Classification for Mercado Pago"]', 'transfer')
        ->assertSee('0 unresolved')
        ->assertButtonEnabled('Confirm import')
        ->press('Confirm import')
        ->assertPathIsNot('/statement-imports/create')
        ->assertDontSee('The Statement Import was not confirmed.')
        ->assertPathBeginsWith('/statement-imports/');

    expect(StatementImport::query()->count())->toBe(1)
        ->and(StatementMovement::query()->count())->toBe(112)
        ->and(Transaction::query()->count())->toBe(112);
});

test('BCP WARDA rows preview and confirm as Savings', function () {
    $owner = User::factory()->create();
    collect(['WARDA', 'Warda savings'])->each(
        fn (string $description) => Transaction::factory()
            ->for($owner, 'owner')
            ->create([
                'occurred_on' => '2026-02-01',
                'amount_minor' => 2000,
                'currency' => 'PEN',
                'kind' => TransactionKind::Transfer,
                'direction' => MovementDirection::Debit,
                'transfer_purpose' => TransferPurpose::Savings,
                'description' => $description,
                'instrument_label' => 'BCP Cuenta Digital',
            ]),
    );
    $pdf = SyntheticPdf::fromText((string) file_get_contents(
        base_path('tests/Fixtures/Statements/bcp.txt'),
    ));

    $page = visit($this->browserApplicationUrl.'/login');
    $page
        ->type('#email', $owner->email)
        ->type('#password', 'password')
        ->click('[data-test="login-button"]')
        ->assertPathIs('/')
        ->assertPresent('[data-test="home-context-bar"]')
        ->navigate($this->browserApplicationUrl.'/statement-imports/create');
    selectPdfInBrowser($page, '#preview-statement', $pdf);
    $page
        ->press('Upload and check')
        ->assertSee('BCP')
        ->assertDontSee('Category for Savings movements')
        ->assertSee('3 unresolved');

    expect($page->value('#movement-0-classification'))
        ->toBe('savings')
        ->and($page->script("document.querySelector('#movement-0-classification').selectedOptions[0].textContent"))
        ->toBe('Savings')
        ->and($page->script("document.querySelector('[data-test=statement-movements]').textContent.includes('Suggested exclusion')"))
        ->toBeFalse()
        ->and($page->script("document.querySelector('[data-test=statement-movement-status-0] [data-status=needs_transaction]') !== null"))
        ->toBeTrue()
        ->and($page->script("document.querySelector('[data-test=statement-movement-status-0] [data-status=needs_classification]') === null"))
        ->toBeTrue()
        ->and($page->script("document.querySelector('#movement-0-resolution').closest('td').cellIndex !== document.querySelector('[data-test=statement-movement-status-0]').closest('td').cellIndex"))
        ->toBeTrue();

    $page
        ->hover('[data-test=statement-movement-status-0] [data-status=needs_transaction]')
        ->assertSee('More than one recorded Transaction could match this movement.');

    $page->select('#movement-0-resolution', 'create');
    $page->select('#movement-1-resolution', 'create');

    $page->select(
        'select[aria-label="Classification for DEPOSITO"]',
        'transfer',
    );
    $page
        ->assertSee('0 unresolved')
        ->assertButtonEnabled('Confirm import')
        ->press('Confirm import')
        ->wait(1);
    expect($page->script("document.querySelector('[data-slot=alert]')?.textContent.trim() ?? ''"))->toBe('');
    expect($page->script('window.location.pathname'))->not->toBe('/statement-imports/create');
    $page
        ->assertPathBeginsWith('/statement-imports/')
        ->assertNoJavaScriptErrors()
        ->assertNoConsoleLogs();

    expect(StatementMovement::query()->where('classification', 'savings')->count())->toBe(2)
        ->and(Transaction::query()->where('kind', 'transfer')->where('transfer_purpose', 'savings')->whereHas('statementMovement')->count())->toBe(2)
        ->and(Transaction::query()->whereNotNull('category_id')->doesntExist())->toBeTrue();
})->depends('the owner reviews the full statement with automatic matches and confirms the import');

test('an abandoned preview remains transient and is editable on a mobile viewport', function () {
    $owner = User::factory()->create();
    $pdf = SyntheticPdf::fromText((string) file_get_contents(
        base_path('tests/Fixtures/Statements/interbank.txt'),
    ));

    $page = visit($this->browserApplicationUrl.'/login');
    $page
        ->type('#email', $owner->email)
        ->type('#password', 'password')
        ->click('[data-test="login-button"]')
        ->assertPathIs('/')
        ->assertPresent('[data-test="home-context-bar"]')
        ->navigate($this->browserApplicationUrl.'/statement-imports/create')
        ->resize(390, 844);

    selectPdfInBrowser($page, '#preview-statement', $pdf);
    $page
        ->press('Upload and check')
        ->assertSee('Reconciled')
        ->assertSee('1 unresolved')
        ->assertVisible(
            'select[aria-label="Classification for Mercado Pago"]',
        )
        ->assertNoJavaScriptErrors();

    expect($page->script('document.documentElement.scrollWidth <= document.documentElement.clientWidth'))
        ->toBeTrue()
        ->and($page->script("document.querySelector('[data-test=statement-movements] [data-slot=table-container]').scrollWidth > document.querySelector('[data-test=statement-movements] [data-slot=table-container]').clientWidth"))
        ->toBeTrue()
        ->and(StatementImport::query()->doesntExist())->toBeTrue();

    $page
        ->refresh()
        ->assertDontSee('Reconciled');

    expect(StatementImport::query()->doesntExist())->toBeTrue();

    selectPdfInBrowser($page, '#preview-statement', $pdf);
    $page
        ->press('Upload and check')
        ->assertSee('Reconciled')
        ->click('Statement Imports')
        ->assertPathIs('/statement-imports')
        ->back()
        ->assertPathIs('/statement-imports/create')
        ->assertDontSee('Reconciled');

    expect(StatementImport::query()->doesntExist())->toBeTrue();

    selectPdfInBrowser($page, '#preview-statement', $pdf);
    $page
        ->press('Upload and check')
        ->assertSee('Reconciled')
        ->resize(1280, 720)
        ->click('[data-test="sidebar-menu-button"]')
        ->click('[data-test="logout-button"]')
        ->assertPathIs('/login')
        ->assertNoJavaScriptErrors()
        ->assertNoConsoleLogs();

    expect(StatementImport::query()->doesntExist())->toBeTrue();
})->depends('BCP WARDA rows preview and confirm as Savings');

/**
 * @return array{InvokedProcess, string}
 */
test('a statement candidate can be selected by only one movement at a time', function () {
    $owner = User::factory()->create();
    $transactions = Transaction::factory()->count(2)->for($owner, 'owner')->create([
        'occurred_on' => '2026-02-01',
        'amount_minor' => 2000,
        'currency' => 'PEN',
        'kind' => TransactionKind::Transfer,
        'direction' => MovementDirection::Debit,
        'transfer_purpose' => TransferPurpose::Savings,
        'description' => 'WARDA',
    ]);
    $statement = str_replace(
        ["01FEB 01FEB WARDA                                  20.00\n", '    30.01    55.00', '                   124.99'],
        ["01FEB 01FEB WARDA                                  20.00\n01FEB 01FEB WARDA                                  20.00\n", '    50.01    55.00', '                   104.99'],
        (string) file_get_contents(base_path('tests/Fixtures/Statements/bcp.txt')),
    );
    $firstId = $transactions[0]->id;
    $secondId = $transactions[1]->id;
    $page = visit($this->browserApplicationUrl.'/login');
    $page->type('#email', $owner->email)->type('#password', 'password')
        ->click('[data-test="login-button"]')->assertPathIs('/')
        ->assertPresent('[data-test="home-context-bar"]')
        ->navigate($this->browserApplicationUrl.'/statement-imports/create');
    selectPdfInBrowser($page, '#preview-statement', SyntheticPdf::fromText($statement));

    $page->press('Upload and check')
        ->assertScript("document.querySelector('#movement-0-resolution option[value=\"link:{$firstId}\"]').textContent.includes('#{$firstId}')")
        ->assertScript("document.querySelector('#movement-0-resolution option[value=\"link:{$secondId}\"]').textContent.includes('#{$secondId}')")
        ->select('#movement-0-resolution', 'link:'.$firstId)
        ->assertSelected('#movement-0-resolution', 'link:'.$firstId)
        ->assertScript("document.querySelector('#movement-1-resolution option[value=\"link:{$firstId}\"]').disabled")
        ->assertScript("!document.querySelector('#movement-0-resolution option[value=\"link:{$firstId}\"]').disabled")
        ->select('#movement-1-resolution', 'link:'.$secondId)
        ->assertSelected('#movement-1-resolution', 'link:'.$secondId)
        ->select('#movement-0-resolution', 'create')
        ->assertScript("!document.querySelector('#movement-1-resolution option[value=\"link:{$firstId}\"]').disabled")
        ->assertScript("document.querySelector('#movement-0-resolution option[value=\"link:{$secondId}\"]').disabled")
        ->assertNoJavaScriptErrors();

    expect(StatementImport::query()->count())->toBe(0);
});

function startBrowserApplication(): array
{
    $socket = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);

    if ($socket === false) {
        throw new RuntimeException("Unable to reserve a browser application port: {$errorCode} {$errorMessage}");
    }

    $address = stream_socket_get_name($socket, false);
    fclose($socket);

    if ($address === false) {
        throw new RuntimeException('Unable to determine the browser application port.');
    }

    $port = (int) str($address)->afterLast(':')->toString();
    $applicationUrl = "http://127.0.0.1:{$port}";
    $server = Process::path(public_path())
        ->env([
            'APP_ENV' => 'testing',
            'APP_URL' => $applicationUrl,
            'DB_CONNECTION' => config('database.default'),
            'DB_DATABASE' => config('database.connections.pgsql.database'),
            'DB_HOST' => config('database.connections.pgsql.host'),
            'DB_PASSWORD' => config('database.connections.pgsql.password'),
            'DB_PORT' => config('database.connections.pgsql.port'),
            'DB_USERNAME' => config('database.connections.pgsql.username'),
            'INERTIA_SSR_ENABLED' => false,
            'PHP_CLI_SERVER_WORKERS' => false,
            'SESSION_DRIVER' => 'database',
            'SESSION_SECURE_COOKIE' => false,
            'SESSION_DOMAIN' => '',
        ])
        ->timeout(120)
        ->quietly()
        ->start([
            PHP_BINARY,
            '-S',
            "127.0.0.1:{$port}",
            base_path('vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php'),
        ]);

    Http::retry(20, 50)->timeout(2)->get($applicationUrl.'/up')->throw();

    return [$server, $applicationUrl];
}

function selectPdfInBrowser(mixed $page, string $selector, string $pdf): void
{
    $encodedSelector = json_encode($selector, JSON_THROW_ON_ERROR);
    $encodedPdf = json_encode(base64_encode($pdf), JSON_THROW_ON_ERROR);

    $page->script(<<<JAVASCRIPT
        (() => {
            const input = document.querySelector({$encodedSelector});
            const binary = atob({$encodedPdf});
            const bytes = Uint8Array.from(binary, (character) => character.charCodeAt(0));
            const transfer = new DataTransfer();

            transfer.items.add(new File([bytes], 'statement.pdf', {
                type: 'application/pdf',
            }));

            Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'files')
                .set.call(input, transfer.files);
            input.dispatchEvent(new Event('input', { bubbles: true }));
            input.dispatchEvent(new Event('change', { bubbles: true }));
        })()
        JAVASCRIPT);
}

test('editing a purchase reruns transfer matching and requires an explicit decision', function () {
    $owner = User::factory()->create();
    $transfer = Transaction::factory()->for($owner, 'owner')->create([
        'occurred_on' => '2026-02-04', 'kind' => TransactionKind::Transfer, 'transfer_purpose' => TransferPurpose::Internal,
        'direction' => MovementDirection::Debit, 'currency' => 'USD', 'amount_minor' => 1000, 'description' => 'Transfer to savings account',
    ]);
    $page = visit($this->browserApplicationUrl.'/login');
    $page->type('#email', $owner->email)->type('#password', 'password')->click('[data-test="login-button"]')
        ->assertPresent('[data-test="home-context-bar"]')->navigate($this->browserApplicationUrl.'/statement-imports/create');
    selectPdfInBrowser($page, '#preview-statement', SyntheticPdf::fromText((string) file_get_contents(base_path('tests/Fixtures/Statements/interbank.txt'))));
    $page->resize(1920, 1100)->press('Upload and check')
        ->assertSee('Possible transfer')
        ->assertSelected('#movement-3-classification', 'purchase')
        ->assertSelected('#movement-3-resolution', '')
        ->assertScript("document.querySelector('#movement-3-resolution').getBoundingClientRect().top === document.querySelector('#movement-3-classification').getBoundingClientRect().top")
        ->assertScript("document.querySelector('#movement-3-resolution + small').getBoundingClientRect().top >= document.querySelector('#movement-3-resolution').getBoundingClientRect().bottom")
        ->assertScript("Array.from(document.querySelectorAll('[data-test=statement-import-totals] dd'), el => el.textContent).join(',') === '6,3,1,2'")
        ->screenshot(filename: 'statement-transfer-review')
        ->select('#movement-3-resolution', 'create')
        ->click('[data-test="statement-movement-3"] button')
        ->fill('#movement-3-amount', '1025')
        ->assertNotPresent('#movement-3-resolution option[value="link:'.$transfer->id.'"]')
        ->fill('#movement-3-amount', '1000')
        ->press('Close')
        ->assertSee('Possible transfer')
        ->assertSelected('#movement-3-resolution', '')
        ->select('#movement-3-resolution', 'link:'.$transfer->id)
        ->assertSelected('#movement-3-classification', 'transfer')
        ->select('#movement-0-classification', 'transfer')
        ->press('Confirm import')->assertScript("window.location.pathname !== '/statement-imports/create'")->assertPathBeginsWith('/statement-imports/')->assertSee('Statement Import')
        ->assertNoJavaScriptErrors();
    expect($transfer->refresh()->statementMovement)->not->toBeNull();
});

test('a recorded debt payment is offered directly on a purchase and keeps its allocation', function (?string $mode, string $classification) {
    $owner = User::factory()->create();
    $debt = Debt::factory()->for($owner, 'owner')->create([
        'name' => 'Family loan', 'opened_on' => '2026-01-01', 'repayment_mode' => $mode,
    ]);
    app(RecordDebtEntry::class)->handle(
        $owner, $debt, DebtEntryKind::Repayment, CarbonImmutable::parse('2026-02-03'),
        1000, null, null, null, principal: 700, interest: 300, interestIsNew: true,
    );
    $payment = $owner->transactions()->sole();
    $page = visit($this->browserApplicationUrl.'/login');
    $page->type('#email', $owner->email)->type('#password', 'password')->click('[data-test="login-button"]')
        ->assertPresent('[data-test="home-context-bar"]')->navigate($this->browserApplicationUrl.'/statement-imports/create');
    selectPdfInBrowser($page, '#preview-statement', SyntheticPdf::fromText((string) file_get_contents(base_path('tests/Fixtures/Statements/bcp.txt'))));

    $page->press('Upload and check')
        ->assertSee('Possible debt payment')
        ->assertSelected('#movement-3-classification', 'purchase')
        ->assertSelected('#movement-3-resolution', '')
        ->select('#movement-3-resolution', 'link:'.$payment->id)
        ->assertSelected('#movement-3-classification', $classification)
        ->assertDontSee('Possible debt payment')
        ->assertScript("document.querySelector('#movement-3-resolution').selectedOptions[0].textContent === 'Family loan'")
        ->select('#movement-3-resolution', 'create')
        ->assertSelected('#movement-3-classification', 'purchase')
        ->select('#movement-3-resolution', 'link:'.$payment->id)
        ->select('#movement-4-classification', 'income')
        ->press('Confirm import')
        ->assertScript("window.location.pathname !== '/statement-imports/create'")
        ->assertSee('Statement Import')->assertNoJavaScriptErrors();

    expect($payment->refresh()->statementMovement->classification->value)->toBe($classification)
        ->and($payment->debtEntry->principal_minor)->toBe(700)
        ->and($payment->debtEntry->interest_minor)->toBe(300)
        ->and($debt->fresh()->balance()->value())->toBe('9300')
        ->and($owner->transactions()->count())->toBe(5);
})->with([
    'legacy debt' => [null, 'debt'],
    'repayment counted as spending' => ['spending', 'purchase'],
]);

test('unclassified deposits offer mixed matches and can link a collection revealed by an edit', function () {
    $owner = User::factory()->create();
    $refund = Transaction::factory()->for($owner, 'owner')->refund()->pen()->create([
        'description' => 'Returned shoes', 'amount_minor' => 5000, 'occurred_on' => '2026-02-04',
    ]);
    Transaction::factory()->for($owner, 'owner')->income()->pen()->create([
        'description' => 'Consulting', 'amount_minor' => 5000, 'occurred_on' => '2026-02-05',
    ]);
    $debt = Debt::factory()->for($owner, 'owner')->create([
        'direction' => 'receivable', 'name' => 'Travel advance', 'opened_on' => '2026-01-01',
    ]);
    app(RecordDebtEntry::class)->handle(
        $owner, $debt, DebtEntryKind::Repayment, CarbonImmutable::parse('2026-02-08'),
        5100, null, null, null,
    );
    $collection = $debt->entries()->sole()->transaction;

    $page = visit($this->browserApplicationUrl.'/login');
    $page->type('#email', $owner->email)->type('#password', 'password')->click('[data-test="login-button"]')
        ->assertPresent('[data-test="home-context-bar"]')->navigate($this->browserApplicationUrl.'/statement-imports/create');
    selectPdfInBrowser($page, '#preview-statement', SyntheticPdf::fromText((string) file_get_contents(base_path('tests/Fixtures/Statements/bcp.txt'))));

    $page->press('Upload and check')
        ->assertSee('2 possible matches')
        ->assertSelected('#movement-4-classification', 'needs_classification')
        ->select('#movement-4-resolution', 'link:'.$refund->id)
        ->assertSelected('#movement-4-classification', 'refund')
        ->click('[data-test="statement-movement-4"] button')
        ->fill('#movement-4-amount', '5100')
        ->press('Close')
        ->assertSee('Possible debt collection')
        ->assertNotPresent('#movement-4-resolution option[value="link:'.$refund->id.'"]')
        ->assertButtonDisabled('Confirm import')
        ->select('#movement-4-resolution', 'link:'.$collection->id)
        ->assertSelected('#movement-4-classification', 'debt')
        ->press('Confirm import')
        ->assertScript("window.location.pathname !== '/statement-imports/create'")
        ->assertSee('Statement Import')->assertNoJavaScriptErrors();

    expect($collection->refresh()->statementMovement->classification->value)->toBe('debt')
        ->and($refund->refresh()->statementMovement)->toBeNull()
        ->and($debt->fresh()->balance()->value())->toBe('4900');
});
