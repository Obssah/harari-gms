<?php

namespace App\Actions\Access;

use App\Models\StaffUser;
use App\Support\Auth\DemoMode;
use App\Support\Auth\StaffSession;
use App\Support\Auth\StaffSessionRegistry;
use Illuminate\Contracts\Session\Session;

/**
 * The "Demo sign-in" buttons of the staff sign-in page (ADR-0048): one
 * click signs in as a demo account, without a password or a code
 * (App\Filament\Support\DemoLogin does the signing in).
 *
 * Only while DemoMode::enabled() (staging, switched on), and only an
 * active account the database marks as a demo account: a real account can
 * never be entered this way. The sign-in then goes on as any other
 * (Login::authenticate): the sign-in on the audit chain (factor "demo",
 * and no address: strangers share the account), the session clock and
 * the list of the account's sessions.
 */
final class DemoSignIn
{
    public function __construct(
        private readonly RecordSignIn $record,
        private readonly StaffSessionRegistry $sessions,
    ) {}

    /**
     * The demo keys with an active account, in the roster's order; none while demo sign-in is off.
     *
     * @return list<string>
     */
    public function available(): array
    {
        if (! DemoMode::enabled()) {
            return [];
        }

        /** @var list<string> $active */
        $active = StaffUser::query()->whereNotNull('demo_key')->where('status', 'active')->pluck('demo_key')->all();

        return array_values(array_filter(array_keys(DemoMode::roster()), fn (string $key): bool => in_array($key, $active, true)));
    }

    /** The active demo account $key; null when demo sign-in is off or there is no such account. */
    public function account(string $key): ?StaffUser
    {
        if (! DemoMode::enabled() || ! array_key_exists($key, DemoMode::roster())) {
            return null;
        }

        $user = StaffUser::query()->where('demo_key', $key)->where('status', 'active')->whereNull('locked_at')->first();

        return $user instanceof StaffUser && DemoMode::isDemo($user) ? $user : null;
    }

    /** After the demo account $user was signed in on $session, with a new session id: as Login::authenticate does. */
    public function started(StaffUser $user, Session $session): void
    {
        $this->record->handle($user, 'demo', null);
        StaffSession::start($session);
        $this->sessions->add($user->id, $session->getId());
    }
}
