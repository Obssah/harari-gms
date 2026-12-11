<?php

namespace App\Actions\Config;

use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;

/**
 * The D13 page (issue #252; Q93): every feature flag and every AI kill
 * switch, with who last changed each and when. Any staff member may read
 * them (they hold no case data); the reasons are in the change history,
 * which administrators read in the database.
 */
final class ListFeatureSwitches
{
    /**
     * @return array{flags: list<array{key: string, enabled: bool, locked: bool, changed_by_name: ?string, changed_at: ?string}>, switches: list<array{capability: string, locale: string, enabled: bool, changed_by_name: ?string, changed_at: ?string}>}
     */
    public function handle(StaffUser $user): array
    {
        return StaffContext::run($user->id, function (): array {
            /** @var list<object{key: string, enabled: bool, locked: bool, changed_by_name: ?string, changed_at: ?string}> $flags */
            $flags = DB::select(
                'SELECT f.key, f.enabled, f.locked, s.name AS changed_by_name, f.changed_at
                 FROM config.feature_flags f LEFT JOIN access.staff_users s ON s.id = f.changed_by
                 ORDER BY f.locked, f.key',
            );
            /** @var list<object{capability: string, locale: string, enabled: bool, changed_by_name: ?string, changed_at: ?string}> $switches */
            $switches = DB::select(
                "SELECT c.capability, c.locale, c.enabled, s.name AS changed_by_name, c.changed_at
                 FROM ai.capability_switches c LEFT JOIN access.staff_users s ON s.id = c.changed_by
                 ORDER BY c.capability, array_position(ARRAY['har', 'om', 'am', 'en'], c.locale)",
            );

            $flagList = [];
            foreach ($flags as $row) {
                $flagList[] = [
                    'key' => $row->key,
                    'enabled' => $row->enabled,
                    'locked' => $row->locked,
                    'changed_by_name' => $row->changed_by_name,
                    'changed_at' => $row->changed_at,
                ];
            }
            $switchList = [];
            foreach ($switches as $row) {
                $switchList[] = [
                    'capability' => $row->capability,
                    'locale' => $row->locale,
                    'enabled' => $row->enabled,
                    'changed_by_name' => $row->changed_by_name,
                    'changed_at' => $row->changed_at,
                ];
            }

            return ['flags' => $flagList, 'switches' => $switchList];
        });
    }
}
