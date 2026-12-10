<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** What income comes from and what money is spent on. Closed, never deleted. */
class FinanceCategory extends Model
{
    use HasUuids;

    /** Offered on a church with none yet; the church chooses to add them. */
    public const USUAL = [
        'income' => ['Donations and gifts', 'Rent received', 'Sales', 'Interest', 'Other income'],
        'expense' => ['Salaries and allowances', 'Utilities', 'Rent', 'Building and repairs', 'Transport', 'Welfare and benevolence',
            'Evangelism and missions', 'Office and printing', 'Music and equipment', 'Bank charges', 'Other expenses'],
    ];

    protected $guarded = ['id', 'version'];

    protected $attributes = ['version' => 1, 'is_active' => true, 'sort' => 0];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'sort' => 'integer'];
    }
}
