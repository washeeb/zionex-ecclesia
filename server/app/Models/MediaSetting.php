<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** The church's media choices (part 10): whether the watch and sermon pages are public, and its Cloudflare address. */
class MediaSetting extends Model
{
    protected $primaryKey = 'church_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = ['version'];

    protected $attributes = ['version' => 1, 'public_pages' => false];

    protected function casts(): array
    {
        return ['public_pages' => 'boolean'];
    }
}
