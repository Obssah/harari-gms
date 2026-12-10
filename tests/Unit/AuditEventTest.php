<?php

use App\Audit\ActorKind;
use App\Audit\AuditEvent;
use App\Audit\AuditWriter;

/*
| The checks the audit writer makes before the database (data-model.md §8).
| Synthetic data only.
*/

const AUDIT_STAFF_ID = '01936f3e-0000-7000-8000-000000000001';

it('builds staff, system and citizen events', function () {
    $staff = AuditEvent::staff(AUDIT_STAFF_ID, 'auth.login', role: 'case_officer', sourceIp: '10.20.0.7');
    $citizen = AuditEvent::citizen('case.withdrawn', data: ['reason_code' => 'resolved_elsewhere']);

    expect($staff->actorKind)->toBe(ActorKind::Staff)
        ->and($staff->sourceIp)->toBe('10.20.0.7')
        ->and($citizen->actorKind)->toBe(ActorKind::Citizen)
        ->and($citizen->actorRef)->toBeNull()
        ->and($citizen->sourceIp)->toBeNull()
        ->and(AuditEvent::system('sla.clock_ticked')->actorKind)->toBe(ActorKind::System);
});

it('refuses an action that is not module.verb in lower case', function (string $action) {
    expect(fn () => AuditEvent::system($action))->toThrow(InvalidArgumentException::class);
})->with(['login', 'Auth.Login', 'auth.', 'auth login', 'auth.login;drop']);

it('refuses text, floats and maps in data', function (array $data) {
    expect(fn () => AuditEvent::system('case.state_changed', data: $data))->toThrow(InvalidArgumentException::class);
})->with([
    'long text' => [['note' => str_repeat('a', AuditEvent::MAX_STRING_LENGTH + 1)]],
    'a float' => [['score' => 0.5]],
    'a nested map' => [['to' => ['state' => 'triage']]],
    'a list of maps' => [['items' => [['a' => 1]]]],
    'an upper-case key' => [['Reason' => 'x']],
    'a list at the top' => [['a', 'b']],
]);

it('accepts codes, ids, numbers, booleans and lists of them', function () {
    $event = AuditEvent::system('case.state_changed', data: [
        'from' => 'submitted', 'to' => 'triage', 'count' => 3, 'on_time' => true, 'ids' => [1, 2], 'note' => null,
    ]);

    expect($event->data['to'])->toBe('triage');
});

it('refuses malformed ids, subjects and IP addresses', function (Closure $make) {
    expect($make)->toThrow(InvalidArgumentException::class);
})->with([
    'staff id' => [fn () => AuditEvent::staff('not-a-uuid', 'auth.login')],
    'case id' => [fn () => AuditEvent::system('case.opened', caseId: 'GMS-2019-000001')],
    'subject' => [fn () => AuditEvent::system('evidence.downloaded', subject: 'evidence items 7')],
    'IP range' => [fn () => AuditEvent::staff(AUDIT_STAFF_ID, 'auth.login', sourceIp: '10.0.0.0/8')],
    'role' => [fn () => AuditEvent::staff(AUDIT_STAFF_ID, 'auth.login', role: 'Case Officer')],
]);

it('refuses to write outside a transaction', function () {
    expect(fn () => (new AuditWriter)->record(AuditEvent::system('sla.clock_ticked')))
        ->toThrow(LogicException::class, 'transaction of the change');
});
