<?php

namespace App\Actions\Config;

use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Support\Facades\DB;

/**
 * The D04 page (issue #256; Q95): every questionnaire by key, with its
 * versions newest first and the categories that ask it.
 */
final class ListQuestionnaires
{
    /**
     * @return list<array{id: string, key: string, name: string, versions: list<array{id: string, version: int, status: string, saved_at: string, published_at: ?string, retired_at: ?string}>, category_keys: list<string>}>
     */
    public function handle(StaffUser $user): array
    {
        return StaffContext::run($user->id, function (): array {
            /** @var list<object{id: string, key: string, name: string}> $questionnaires */
            $questionnaires = DB::select('SELECT id, key, name FROM config.questionnaires ORDER BY key');
            /** @var list<object{id: string, questionnaire_id: string, version: int, status: string, saved_at: string, published_at: ?string, retired_at: ?string}> $versions */
            $versions = DB::select(
                'SELECT id, questionnaire_id, version, status, saved_at, published_at, retired_at
                 FROM config.questionnaire_versions ORDER BY questionnaire_id, version DESC',
            );
            /** @var list<object{questionnaire_id: string, key: string}> $categories */
            $categories = DB::select('SELECT questionnaire_id, key FROM config.categories WHERE questionnaire_id IS NOT NULL ORDER BY key');

            $list = [];
            foreach ($questionnaires as $q) {
                $own = [];
                foreach ($versions as $v) {
                    if ($v->questionnaire_id === $q->id) {
                        $own[] = [
                            'id' => $v->id,
                            'version' => $v->version,
                            'status' => $v->status,
                            'saved_at' => $v->saved_at,
                            'published_at' => $v->published_at,
                            'retired_at' => $v->retired_at,
                        ];
                    }
                }
                $keys = [];
                foreach ($categories as $c) {
                    if ($c->questionnaire_id === $q->id) {
                        $keys[] = $c->key;
                    }
                }
                $list[] = ['id' => $q->id, 'key' => $q->key, 'name' => $q->name, 'versions' => $own, 'category_keys' => $keys];
            }

            return $list;
        });
    }
}
