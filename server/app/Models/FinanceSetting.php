<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** The church's money rules: when an expense waits for approval, and the share each place sends up. One row per church. */
class FinanceSetting extends Model
{
    public const REMIT_TO = ['parent' => 'The place just above', 'district' => 'Its district', 'area' => 'Its area', 'head_office' => 'Head office'];

    protected $primaryKey = 'church_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = ['version'];

    protected $attributes = ['version' => 1, 'approval_over_minor' => 0, 'receipt_sms' => false, 'receipt_email' => false];

    protected function casts(): array
    {
        return ['approval_over_minor' => 'integer', 'remit_percent' => 'float', 'receipt_sms' => 'boolean', 'receipt_email' => 'boolean'];
    }
}
