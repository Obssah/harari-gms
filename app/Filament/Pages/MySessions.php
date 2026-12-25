<?php

namespace App\Filament\Pages;

use App\Actions\Access\EndOwnOtherSessions;
use App\Actions\Access\EndOwnSession;
use App\Models\StaffUser;
use App\Support\Auth\DemoMode;
use App\Support\Auth\StaffSessionRegistry;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Date;
use LogicException;

/**
 * "My sessions" (ADR-0023): the signed-in person's open sessions, with the
 * time each started and was last used, and a button to end any but the
 * current one, or all of them but the current one (issue #753). Reached
 * from the user menu.
 *
 * A demo account (ADR-0048) is shared by whoever opens the sign-in page,
 * so its sessions are listed but cannot be ended here: one visitor would
 * sign out the others.
 */
final class MySessions extends Page
{
    protected string $view = 'filament.pages.my-sessions';

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $slug = 'my-sessions';

    public function getTitle(): string
    {
        return __('My sessions');
    }

    /**
     * @return list<array{handle: string, started: string, last_seen: string, current: bool}>
     */
    public function getSessions(): array
    {
        $session = $this->session();

        return array_map(fn (array $entry): array => [
            'handle' => $entry['handle'],
            'started' => Date::createFromTimestamp($entry['started_at'])->toDateTimeString('minute'),
            'last_seen' => Date::createFromTimestamp($entry['last_seen_at'])->toDateTimeString('minute'),
            'current' => $entry['current'],
        ], app(StaffSessionRegistry::class)->list($this->user()->id, $session->getId(), $session->getHandler()));
    }

    public function endSession(string $handle): void
    {
        if ($this->refusedForDemo()) {
            return;
        }

        $session = $this->session();
        $ended = app(EndOwnSession::class)->handle($this->user(), $handle, $session->getId(), $session->getHandler());

        $notification = Notification::make()->title($ended ? __('Session ended') : __('That session was not found'));
        ($ended ? $notification->success() : $notification->warning())->send();
    }

    public function endOtherSessions(): void
    {
        if ($this->refusedForDemo()) {
            return;
        }

        $session = $this->session();
        $ended = app(EndOwnOtherSessions::class)->handle($this->user(), $session->getId(), $session->getHandler(), EndOwnOtherSessions::BY_OWNER);

        Notification::make()
            ->title($ended > 0 ? __('Your other sessions have ended') : __('You have no other sessions'))
            ->success()
            ->send();
    }

    private function refusedForDemo(): bool
    {
        if (! DemoMode::session()) {
            return false;
        }

        Notification::make()->warning()->title(__('Demo sign-ins share one account: its sessions cannot be ended here.'))->send();

        return true;
    }

    private function user(): StaffUser
    {
        $user = Filament::auth()->user();

        if (! $user instanceof StaffUser) {
            throw new LogicException('My sessions is for a signed-in staff member.');
        }

        return $user;
    }

    private function session(): Session
    {
        return session()->driver();
    }
}
