<?php

use App\Database\OwnerMigration;

/*
| One PostgreSQL schema per module, owned by gms_owner (data-model.md §1, §2).
| Grants are given per schema, so a role without USAGE cannot even name the
| schema's tables. Table grants come with each table.
*/

return new class extends OwnerMigration
{
    /**
     * Schema => roles that get USAGE (data-model.md §5.1).
     *
     * - gms_staff and gms_worker get USAGE on identity only to call the
     *   vault functions granted to them; they get no table rights there.
     * - gms_citizen reaches data only through the citizen schema (§5.3).
     *
     * @var array<string, list<string>>
     */
    private array $schemas = [
        'cases' => ['gms_staff', 'gms_worker'],
        'identity' => ['gms_staff', 'gms_worker'],
        'sla' => ['gms_staff', 'gms_worker'],
        'messaging' => ['gms_staff', 'gms_worker'],
        'evidence' => ['gms_staff', 'gms_worker'],
        'directory' => ['gms_staff', 'gms_worker'],
        'config' => ['gms_staff', 'gms_worker'],
        'access' => ['gms_staff', 'gms_worker'],
        'ai' => ['gms_staff', 'gms_worker'],
        'analytics' => ['gms_worker', 'gms_report'],
        'audit' => ['gms_staff', 'gms_audit'],
        'citizen' => ['gms_citizen'],
    ];

    public function up(): void
    {
        $this->asOwner();

        // Functions are not executable by everyone by default (PostgreSQL's
        // default grants EXECUTE to PUBLIC on every new function).
        $this->run([
            'ALTER DEFAULT PRIVILEGES FOR ROLE gms_owner REVOKE EXECUTE ON FUNCTIONS FROM PUBLIC',
        ]);

        foreach ($this->schemas as $schema => $roles) {
            $this->run([
                "CREATE SCHEMA {$schema} AUTHORIZATION gms_owner",
                "REVOKE ALL ON SCHEMA {$schema} FROM PUBLIC",
                "GRANT USAGE ON SCHEMA {$schema} TO ".implode(', ', $roles),
            ]);
        }
    }

    public function down(): void
    {
        $this->asOwner();

        foreach (array_reverse(array_keys($this->schemas)) as $schema) {
            $this->run(["DROP SCHEMA {$schema} CASCADE"]);
        }

        $this->run([
            'ALTER DEFAULT PRIVILEGES FOR ROLE gms_owner GRANT EXECUTE ON FUNCTIONS TO PUBLIC',
        ]);
    }
};
