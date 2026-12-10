<?php

namespace App\Audit;

use InvalidArgumentException;

/**
 * One audit event, checked before it reaches the database (data-model.md §8).
 *
 * The database repeats the hard rules (staff-only IP, no citizen reference,
 * the action format). The checks on data are a guard against putting text in
 * the log: data holds codes, ids and from/to values, never citizen text,
 * names or contact details. Strings are short, there are no floats, and
 * nesting stops at lists of scalars.
 */
final readonly class AuditEvent
{
    public const ACTION_PATTERN = '/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+$/';

    public const MAX_STRING_LENGTH = 100;

    private const UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';

    private const SUBJECT_PATTERN = '/^[a-z][a-z0-9_.]*:[A-Za-z0-9_-]+$/';

    private const KEY_PATTERN = '/^[a-z][a-z0-9_]*$/';

    /**
     * @param  array<string, scalar|list<scalar|null>|null>  $data
     */
    private function __construct(
        public ActorKind $actorKind,
        public ?string $actorRef,
        public ?string $actorRole,
        public string $action,
        public ?string $caseId,
        public ?string $subject,
        public array $data,
        public ?string $sourceIp,
    ) {
        if (preg_match(self::ACTION_PATTERN, $action) !== 1) {
            throw new InvalidArgumentException("Audit action [{$action}] is not of the form module.verb, in lower case.");
        }
        if ($actorRole !== null && preg_match(self::KEY_PATTERN, $actorRole) !== 1) {
            throw new InvalidArgumentException('An audit actor role is a lower-case code.');
        }
        self::assertUuid($actorRef, 'actor reference');
        self::assertUuid($caseId, 'case id');
        if ($subject !== null && (strlen($subject) > 200 || preg_match(self::SUBJECT_PATTERN, $subject) !== 1)) {
            throw new InvalidArgumentException('An audit subject is table:id.');
        }
        if ($sourceIp !== null && filter_var($sourceIp, FILTER_VALIDATE_IP) === false) {
            throw new InvalidArgumentException('An audit source IP is a single address.');
        }
        self::assertData($data);
    }

    /**
     * A staff member's action. The IP address is kept for sign-in and
     * step-up only (ADR-0023).
     *
     * @param  array<string, scalar|list<scalar|null>|null>  $data
     */
    public static function staff(
        string $staffId,
        string $action,
        ?string $role = null,
        ?string $caseId = null,
        ?string $subject = null,
        array $data = [],
        ?string $sourceIp = null,
    ): self {
        return new self(ActorKind::Staff, $staffId, $role, $action, $caseId, $subject, $data, $sourceIp);
    }

    /**
     * A job or the scheduler, acting as a system actor (architecture.md §4.2).
     *
     * @param  array<string, scalar|list<scalar|null>|null>  $data
     */
    public static function system(
        string $action,
        ?string $systemActorId = null,
        ?string $caseId = null,
        ?string $subject = null,
        array $data = [],
    ): self {
        return new self(ActorKind::System, $systemActorId, null, $action, $caseId, $subject, $data, null);
    }

    /**
     * A citizen's action. No reference, no IP address: the citizen is not
     * identified in the audit log (data-model.md §8, §10).
     *
     * @param  array<string, scalar|list<scalar|null>|null>  $data
     */
    public static function citizen(
        string $action,
        ?string $caseId = null,
        ?string $subject = null,
        array $data = [],
    ): self {
        return new self(ActorKind::Citizen, null, null, $action, $caseId, $subject, $data, null);
    }

    private static function assertUuid(?string $value, string $what): void
    {
        if ($value !== null && preg_match(self::UUID_PATTERN, $value) !== 1) {
            throw new InvalidArgumentException("An audit {$what} is a lower-case UUID.");
        }
    }

    /**
     * @param  array<mixed>  $data
     */
    private static function assertData(array $data): void
    {
        foreach ($data as $key => $value) {
            if (! is_string($key) || preg_match(self::KEY_PATTERN, $key) !== 1) {
                throw new InvalidArgumentException('Audit data keys are lower-case codes.');
            }

            $values = is_array($value) ? $value : [$value];
            if (is_array($value) && ! array_is_list($value)) {
                throw new InvalidArgumentException("Audit data [{$key}] may be a list, not a map.");
            }

            foreach ($values as $item) {
                self::assertScalar($key, $item);
            }
        }
    }

    private static function assertScalar(string $key, mixed $item): void
    {
        if ($item === null || is_bool($item) || is_int($item)) {
            return;
        }

        if (is_string($item) && mb_strlen($item) <= self::MAX_STRING_LENGTH) {
            return;
        }

        throw new InvalidArgumentException(
            "Audit data [{$key}] holds codes, ids and numbers only: no text, floats or nested maps."
        );
    }
}
