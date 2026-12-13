<?php

use App\Actions\Messaging\SendReceiptCopies;
use App\Domain\Messaging\DeliveryResult;
use App\Domain\Messaging\NoticeMessage;
use App\Filament\Pages\DeskFilingPage;
use App\Models\StaffUser;
use App\Ports\NoticeGateway;
use App\Support\Messaging\NoticeGateways;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The receipt of a desk filing is never kept on the staff side
| (staff-console-map.md §8 item 10; issue #586; ADR-0027, proposed; Q174).
| After a filing, and a first text the gateway failed with the text in
| its error, then a second that went, the receipt is in no log record,
| in no row of any table, in no page or Livewire payload, and the staff
| site has no route or action that prints it again. Neither are the
| citizen's phone or PIN, in clear. Synthetic staff, office, phone and
| complaint; the receipt is read only from the fake gateway.
*/

const DRN_PHONE = '0911 22 33 44';
const DRN_PIN = '492107';

/** An intake clerk of $office, who can sign in. */
function drnClerk(string $office): StaffUser
{
    $user = new StaffUser(['name' => 'Staff clerk.drn', 'email' => 'clerk.drn@gms.invalid']);
    $user->password_hash = 'synthetic-password-drn';
    $user->app_authentication_secret_enc = (new Google2FA)->generateSecretKey();
    $user->mfa_confirmed_at = now();
    $user->save();

    DB::insert(
        "INSERT INTO access.role_assignments (staff_user_id, role, scope_kind, scope_id, granted_by, approved_by) VALUES (?, 'intake_clerk', 'office', ?, ?, ?)",
        [$user->id, $office, test()->granter, test()->approver],
    );
    DB::insert('INSERT INTO access.staff_scopes (staff_user_id, office_id) VALUES (?, ?)', [$user->id, $office]);

    return $user->refresh();
}

/** Runs the receipt sender once as the worker would, as the test superuser. */
function drnSend(): void
{
    DB::statement('RESET ROLE');
    try {
        app(SendReceiptCopies::class)->handle('sms');
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

/**
 * The tables, as "schema.table", that hold $needle in any column of any
 * row, read as the test superuser.
 *
 * @return list<string>
 */
function drnTablesHolding(string $needle): array
{
    DB::statement('RESET ROLE');
    try {
        $tables = array_map(fn (object $row): string => $row->name, DB::select(
            "SELECT quote_ident(table_schema) || '.' || quote_ident(table_name) AS name
               FROM information_schema.tables
              WHERE table_type = 'BASE TABLE' AND table_schema NOT IN ('pg_catalog', 'information_schema')
              ORDER BY 1",
        ));

        return array_values(array_filter(
            $tables,
            fn (string $table): bool => (bool) DB::scalar("SELECT EXISTS (SELECT 1 FROM {$table} t WHERE strpos(t::text, ?) > 0)", [$needle]),
        ));
    } finally {
        DB::statement('SET ROLE gms_staff');
    }
}

beforeEach(function () {
    config([
        'gms.notice_gateways' => ['sms' => 'fake', 'email' => 'fake'],
        'gms.notice_channels' => ['sms', 'email'],
    ]);
    $this->granter = $this->staff('Granter Drn');
    $this->approver = $this->staff('Approver Drn');
    $this->office = (string) DB::scalar("INSERT INTO directory.offices (code, name) VALUES ('OFF-DRN-A', 'Synthetic Office Drn') RETURNING id");
    $this->clerk = drnClerk($this->office);

    $this->logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $record): void {
        $this->logged[] = $record->message.' '.json_encode($record->context, JSON_PARTIAL_OUTPUT_ON_ERROR);
    });

    Filament::setCurrentPanel(Filament::getPanel('staff'));
});

afterEach(function () {
    DB::statement('RESET ROLE');
});

it('keeps the receipt, the phone and the PIN in no log, table, page or payload', function () {
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->clerk);

    $page = Livewire::test(DeskFilingPage::class)->callAction('file', data: [
        'office_id' => $this->office,
        'channel' => 'assisted',
        'free_notice' => true,
        'locale' => 'om',
        'description' => 'Synthetic complaint taken at the desk: the water office has not answered for a month.',
        'description_language' => 'om',
        'incident_date' => '2026-11-20',
        'identity' => 'anonymous',
        'phone' => DRN_PHONE,
        'phone_again' => DRN_PHONE,
        'pin' => DRN_PIN,
        'pin_again' => DRN_PIN,
    ])->assertHasNoActionErrors();
    $reference = (string) $page->get('filedReference');

    // The first text fails with the whole text in the gateway's error, as a careless client might put it.
    $gateway = new class implements NoticeGateway
    {
        /** @var list<NoticeMessage> */
        public array $sent = [];

        public function provider(): string
        {
            return 'fake';
        }

        public function send(NoticeMessage $message): DeliveryResult
        {
            $this->sent[] = $message;
            if (count($this->sent) === 1) {
                throw new RuntimeException('Gateway refused the message: '.$message->text);
            }

            return DeliveryResult::accepted('fake-drn');
        }
    };
    (fn () => $this->resolved['sms'] = $gateway)->call(app(NoticeGateways::class));
    drnSend();
    DB::statement('RESET ROLE');
    DB::update('UPDATE messaging.receipt_copies SET available_at = clock_timestamp() WHERE sent_at IS NULL');
    DB::statement('SET ROLE gms_staff');
    drnSend();
    $page->call('$refresh')->assertSee('The receipt was sent by text.');

    expect($gateway->sent)->toHaveCount(2);
    preg_match('/[0-9A-Z]{4}(?:-[0-9A-Z]{4})+/', $gateway->sent[1]->text, $found);
    $receipt = $found[0] ?? '';
    expect($receipt)->not->toBe('');

    // The scan finds what is kept: the case reference is in its case's row.
    expect(drnTablesHolding($reference))->toContain('cases.cases');
    Log::info('Probe drn');
    expect(implode("\n", $this->logged))->toContain('Probe drn');

    foreach ([$receipt, str_replace('-', '', $receipt), '911223344', DRN_PIN] as $secret) {
        expect(drnTablesHolding($secret))->toBe([], "a table holds {$secret}")
            ->and(implode("\n", $this->logged))->not->toContain($secret)
            ->and($page->html())->not->toContain($secret)
            ->and(json_encode($page->snapshot, JSON_THROW_ON_ERROR))->not->toContain($secret);
    }
});

it('has no route on the staff site and no action on the desk page that prints a receipt again', function () {
    DB::statement('SET ROLE gms_staff');
    $this->actingAs($this->clerk);

    $routes = [];
    /** @var Route $route */
    foreach (app('router')->getRoutes() as $route) {
        $routes[] = $route->uri().' '.$route->getName();
    }
    expect($routes)->toContain('desk filament.staff.pages.desk')
        ->and(preg_grep('/receipt|reprint|print/i', $routes))->toBe([]);

    $page = Livewire::test(DeskFilingPage::class);
    $actions = (fn (): array => $this->getHeaderActions())->call($page->instance());
    expect(array_map(fn (Action $action): ?string => $action->getName(), $actions))->toBe(['file', 'add_scan']);
});
