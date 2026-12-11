<?php

namespace App\Actions\Config;

use App\Domain\Config\CategoryChangeRefused;
use App\Domain\Config\CategoryKeyTaken;
use App\Models\StaffUser;
use App\Support\Database\StaffContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * A content owner adds a category (D03; issue #254; Q94). Its key is
 * language-neutral and never changes; its name is English, and
 * translators translate it like directory names. The audit trigger
 * records the change.
 */
final class CreateCategory
{
    public const SENSITIVITIES = ['normal', 'sensitive', 'sea_sh', 'senior_official'];

    /**
     * @return string the category's id
     *
     * @throws CategoryChangeRefused|CategoryKeyTaken|InvalidArgumentException
     */
    public function handle(StaffUser $contentOwner, string $key, string $name, ?string $parentId = null, ?string $routingOfficeId = null, string $defaultSensitivity = 'normal', int $sortOrder = 0): string
    {
        try {
            return StaffContext::run($contentOwner->id, fn (): string => (string) DB::scalar(
                'INSERT INTO config.categories (key, parent_id, name, routing_office_id, default_sensitivity, sort_order)
                 VALUES (?, ?::uuid, ?, ?::uuid, ?, ?) RETURNING id',
                [$key, $parentId, trim($name), $routingOfficeId, $defaultSensitivity, $sortOrder],
            ));
        } catch (QueryException $e) {
            throw CategoryErrors::map($e);
        }
    }
}
