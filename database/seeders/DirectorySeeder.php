<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Synthetic directory (issue #86). Every name here is invented.
 *
 * - Woredas: the nine of assumption A08 (six urban, three rural), until
 *   the client sends the official list (Q06).
 * - Kebeles, offices, units, positions and officials: synthetic, marked
 *   "(synthetic)".
 * - Referral destinations: the kinds are real; names and contacts are
 *   placeholders until Q48 is answered. Nothing here is a real number.
 *
 * Runs as the migration (owner) connection. Safe to run again: rows are
 * matched by code and left as they are.
 */
class DirectorySeeder extends Seeder
{
    /** @var array<string, array{string, string}> code => [name, kind] */
    private const WOREDAS = [
        'W-AMIR-NUR' => ['Amir-Nur', 'urban'],
        'W-ABADIR' => ['Abadir', 'urban'],
        'W-SHENKOR' => ['Shenkor', 'urban'],
        'W-JINEALA' => ["Jin'Eala", 'urban'],
        'W-ABOKER' => ['Aboker', 'urban'],
        'W-HAKIM' => ['Hakim', 'urban'],
        'W-SOFI' => ['Sofi', 'rural'],
        'W-ERER' => ['Erer', 'rural'],
        'W-DIRE-TEYARA' => ['Dire-Teyara', 'rural'],
    ];

    private const KEBELES_PER_WOREDA = 3;

    /** @var array<string, array{string, ?string}> code => [name, woreda code or null for regional] */
    private const OFFICES = [
        'O-PRES' => ["President's Office (synthetic)", null],
        'O-WATER' => ['Regional Water Bureau (synthetic)', null],
        'O-LAND' => ['Regional Land Administration Bureau (synthetic)', null],
        'O-HEALTH' => ['Regional Health Bureau (synthetic)', null],
        'O-SOFI-ADMIN' => ['Sofi Woreda Administration (synthetic)', 'W-SOFI'],
    ];

    /** @var array<string, array{string, string, string}> code => [kind, name, contact] */
    private const REFERRALS = [
        'R-ANTICORRUPT' => ['anti_corruption', 'Anti-corruption commission (placeholder, Q48)', 'Contact to be confirmed (Q48)'],
        'R-OMBUDSMAN' => ['ombudsman', 'Ombudsman branch office (placeholder, Q48)', 'Contact to be confirmed (Q48)'],
        'R-HUMAN-RIGHTS' => ['human_rights', 'Human rights commission (placeholder, Q48)', 'Contact to be confirmed (Q48)'],
        'R-POLICE' => ['police', 'Regional police (placeholder, Q48)', 'Contact to be confirmed (Q48)'],
        'R-COURT' => ['court', 'Regional courts (placeholder, Q48)', 'Contact to be confirmed (Q48)'],
    ];

    public function run(): void
    {
        DB::transaction(function (): void {
            foreach (self::WOREDAS as $code => [$name, $kind]) {
                $woreda = $this->upsert('woredas', ['code' => $code], ['name' => $name, 'kind' => $kind]);

                for ($i = 1; $i <= self::KEBELES_PER_WOREDA; $i++) {
                    $number = str_pad((string) $i, 2, '0', STR_PAD_LEFT);
                    $this->upsert('kebeles', ['woreda_id' => $woreda, 'code' => 'K-'.$number], ['name' => "{$name} Kebele {$number} (synthetic)"]);
                }
            }

            foreach (self::OFFICES as $code => [$name, $woredaCode]) {
                $woreda = $woredaCode === null ? null : DB::scalar('SELECT id FROM directory.woredas WHERE code = ?', [$woredaCode]);
                $office = $this->upsert('offices', ['code' => $code], ['name' => $name, 'woreda_id' => $woreda]);
                $unit = $this->upsert('units', ['office_id' => $office, 'code' => 'U-FRONT'], ['name' => 'Service and grievance desk (synthetic)']);
                $head = $this->upsert('positions', ['unit_id' => $unit, 'code' => 'P-HEAD'], ['title' => 'Head (synthetic)', 'rank' => 10]);
                $officer = $this->upsert('positions', ['unit_id' => $unit, 'code' => 'P-OFFICER'], ['title' => 'Officer (synthetic)', 'rank' => 4, 'parent_position_id' => $head]);
                $this->official($head, "Head of {$code} (synthetic)");
                $this->official($officer, "Officer of {$code} (synthetic)");
            }

            foreach (self::REFERRALS as $code => [$kind, $name, $contact]) {
                $this->upsert('referral_destinations', ['code' => $code], ['kind' => $kind, 'name' => $name, 'contact' => $contact]);
            }
        });
    }

    /**
     * Insert the row unless one with the same key exists. Returns its id.
     *
     * @param  array<string, mixed>  $key
     * @param  array<string, mixed>  $values
     */
    private function upsert(string $table, array $key, array $values): string
    {
        $query = DB::table("directory.{$table}")->where($key);
        $id = $query->value('id');

        if ($id === null) {
            $id = DB::table("directory.{$table}")->insertGetId([...$key, ...$values]);
        }

        return (string) $id;
    }

    private function official(string $positionId, string $name): void
    {
        $exists = DB::table('directory.officials')->where(['position_id' => $positionId, 'display_name' => $name])->exists();

        if (! $exists) {
            DB::table('directory.officials')->insert(['position_id' => $positionId, 'display_name' => $name]);
        }
    }
}
