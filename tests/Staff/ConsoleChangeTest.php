<?php

use App\Domain\Config\FeatureLocked;
use App\Filament\Support\ConsoleChange;
use App\Support\Auth\StepUpRequired;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Filament\Support\Exceptions\Halt;

/*
| How a console action reports a change (issue #410): saved, nothing
| changed, or refused with the dialog left open. A fault that is not a
| refusal is not dressed up as one.
*/

/** @return list<array{string, ?string}> title and body of each notification sent */
function cchNotices(): array
{
    app(NotificationMailbox::class)->flush();
    $centre = new Notifications;
    $centre->mount();
    $centre->pullNotifications();

    return $centre->notifications->map(fn (Notification $n): array => [(string) $n->getTitle(), $n->getBody()])->values()->all();
}

/** What ConsoleChange::run throws for $change, or null. */
function cchRun(Closure $change): ?Throwable
{
    try {
        ConsoleChange::run(Action::make('change'), $change, [FeatureLocked::class]);
    } catch (Throwable $e) {
        return $e;
    }

    return null;
}

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

it('says saved for true or a positive count, and nothing changed for false or zero', function () {
    expect(cchRun(fn () => true))->toBeNull()
        ->and(cchRun(fn () => 3))->toBeNull()
        ->and(cchRun(fn () => 1))->toBeNull()
        ->and(cchRun(fn () => false))->toBeNull()
        ->and(cchRun(fn () => 0))->toBeNull()
        ->and(cchNotices())->toBe([
            ['Saved', null], ['Saved', null], ['Saved', null], ['Nothing changed', null], ['Nothing changed', null],
        ]);
});

it('shows a named refusal, a missing step-up or a refused value, and keeps the dialog open', function () {
    expect(cchRun(fn () => throw new FeatureLocked('This cannot be turned on from the staff site.')))->toBeInstanceOf(Halt::class)
        ->and(cchRun(fn () => throw new StepUpRequired('config.feature_enable', null)))->toBeInstanceOf(Halt::class)
        ->and(cchRun(fn () => throw new InvalidArgumentException('A change needs a reason.')))->toBeInstanceOf(Halt::class)
        ->and(array_column(cchNotices(), 0))->toBe(['Not changed', 'Not changed', 'Not changed'])
        ->and(cchNotices())->toBe([]);

    cchRun(fn () => throw new InvalidArgumentException('A change needs a reason.'));
    expect(cchNotices())->toBe([['Not changed', 'A change needs a reason.']]);
});

it('throws any other fault on, without a notification', function () {
    $fault = new RuntimeException('the database went away');

    expect(cchRun(fn () => throw $fault))->toBe($fault)
        ->and(cchNotices())->toBe([]);
});
