<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** The church's podcast (part 10c): how it is kept, what Apple and Spotify show, and the links to it. One row per church. */
class PodcastSetting extends Model
{
    /** Apple Podcasts categories that suit a church, with their subcategories. */
    public const CATEGORIES = [
        'Religion & Spirituality' => ['Christianity', 'Religion', 'Spirituality'],
        'Education' => ['Courses', 'How To', 'Self-Improvement'],
        'Kids & Family' => ['Education for Kids', 'Parenting', 'Stories for Kids'],
        'Society & Culture' => ['Personal Journals', 'Philosophy'],
        'Music' => ['Music Commentary', 'Music Interviews'],
    ];

    protected $primaryKey = 'church_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = ['version'];

    protected $attributes = ['version' => 1, 'mode' => 'zoe', 'is_open' => false, 'language' => 'en', 'category' => 'Religion & Spirituality',
        'subcategory' => 'Christianity', 'explicit' => false];

    protected function casts(): array
    {
        return ['is_open' => 'boolean', 'explicit' => 'boolean'];
    }
}
