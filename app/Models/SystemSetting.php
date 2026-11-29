<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Minimal global key/value settings store - see the migration's class doc:
 * no settings architecture existed in this codebase before Phase 4.
 */
class SystemSetting extends Model
{
    protected $table = 'system_settings';

    protected $fillable = ['key', 'value', 'updated_by'];

    public static function getInt(string $key, int $default): int
    {
        $value = static::where('key', $key)->value('value');

        return $value === null ? $default : (int) $value;
    }

    public static function setInt(string $key, int $value, ?int $updatedBy): void
    {
        static::updateOrCreate(['key' => $key], ['value' => (string) $value, 'updated_by' => $updatedBy]);
    }

    public static function getBool(string $key, bool $default): bool
    {
        $value = static::where('key', $key)->value('value');

        return $value === null ? $default : (bool) (int) $value;
    }

    public static function setBool(string $key, bool $value, ?int $updatedBy): void
    {
        static::updateOrCreate(['key' => $key], ['value' => $value ? '1' : '0', 'updated_by' => $updatedBy]);
    }
}
