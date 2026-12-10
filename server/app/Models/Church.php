<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** The church or denomination this installation serves (the tenant). */
class Church extends Model
{
    use HasUuids;

    protected $guarded = ['id', 'version'];

    protected $attributes = ['version' => 1, 'uses_areas' => true, 'uses_districts' => true];

    protected function casts(): array
    {
        return ['uses_areas' => 'boolean', 'uses_districts' => 'boolean', 'setup_completed_at' => 'datetime'];
    }

    /** @var array<string, string> church id => code, for this request */
    private static array $codes = [];

    /** The church's own code, put in front of every number it hands out (COP-GR000001). */
    public static function codeOf(string $churchId): string
    {
        return self::$codes[$churchId] ??= (string) (self::query()->whereKey($churchId)->value('code') ?: 'CH');
    }

    public static function forgetCodes(): void
    {
        self::$codes = [];
    }

    /** A first code from the name's initials (Church of Pentecost: COP), 2 to 6 letters. */
    public static function suggestCode(string $name): string
    {
        $words = preg_split('/[^A-Za-z0-9]+/', $name, -1, PREG_SPLIT_NO_EMPTY);
        $code = strtoupper(implode('', array_map(fn ($w) => $w[0], $words)));
        if (strlen($code) < 2) {
            $code = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $name), 0, 3));
        }

        return strlen($code) >= 2 ? substr($code, 0, 6) : 'CH';
    }

    public function units(): HasMany
    {
        return $this->hasMany(ChurchUnit::class);
    }

    public function headOffice(): ?ChurchUnit
    {
        return $this->units()->where('level', 'head_office')->first();
    }
}
