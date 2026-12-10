<?php

use App\Models\Church;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Owner, 2026-12-10: numbers carry the church's own code, so no two churches hand out the same receipt or member
 * number (COP-GR000001, COP-M00042). The church picks the code; it starts as the church's initials.
 * Also numbers for the cash book (PV payment and RV receipt vouchers), offering counts (OC) and remittances (RM).
 * Numbers already given (receipts in people's hands) are not changed; rows without one get theirs in date order.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('churches', fn (Blueprint $t) => $t->string('code', 8)->nullable());
        foreach (DB::table('churches')->get(['id', 'name']) as $c) {
            DB::table('churches')->where('id', $c->id)->update(['code' => Church::suggestCode((string) $c->name)]);
        }
        Schema::table('churches', fn (Blueprint $t) => $t->string('code', 8)->nullable(false)->change());

        Schema::table('finance_entries', function (Blueprint $t) {
            $t->string('voucher_no', 20)->nullable();
            $t->unique(['church_id', 'voucher_no']);
        });
        Schema::table('offering_counts', function (Blueprint $t) {
            $t->string('number', 20)->nullable();
            $t->unique(['church_id', 'number']);
        });
        Schema::table('remittances', function (Blueprint $t) {
            $t->string('number', 20)->nullable();
            $t->unique(['church_id', 'number']);
        });

        foreach (DB::table('churches')->get(['id', 'code']) as $c) {
            $fill = function (string $table, string $column, string $key, string $prefix, ?callable $where = null) use ($c) {
                $q = DB::table($table)->where('church_id', $c->id)->whereNull($column)->orderBy('created_at')->orderBy('id');
                $n = (int) DB::table('number_series')->where('church_id', $c->id)->where('key', $key)->value('last');
                foreach (($where ? $where($q) : $q)->pluck('id') as $id) {
                    DB::table($table)->where('id', $id)->update([$column => "{$c->code}-{$prefix}".str_pad((string) ++$n, 6, '0', STR_PAD_LEFT)]);
                }
                DB::table('number_series')->updateOrInsert(['church_id' => $c->id, 'key' => $key], ['last' => $n]);
            };
            $fill('finance_entries', 'voucher_no', 'payment_voucher', 'PV', fn ($q) => $q->where('amount_minor', '<', 0));
            $fill('finance_entries', 'voucher_no', 'receipt_voucher', 'RV', fn ($q) => $q->where('amount_minor', '>=', 0));
            $fill('offering_counts', 'number', 'offering_count', 'OC');
            $fill('remittances', 'number', 'remittance', 'RM');
            // Ticket receipts now come from the church's counter too: carry on after those already given.
            $given = DB::table('event_registrations')->where('church_id', $c->id)->whereNotNull('receipt_no')->count();
            DB::table('number_series')->updateOrInsert(['church_id' => $c->id, 'key' => 'ticket_receipt'], ['last' => $given]);
        }
    }

    public function down(): void
    {
        Schema::table('remittances', fn (Blueprint $t) => $t->dropColumn('number'));
        Schema::table('offering_counts', fn (Blueprint $t) => $t->dropColumn('number'));
        Schema::table('finance_entries', fn (Blueprint $t) => $t->dropColumn('voucher_no'));
        Schema::table('churches', fn (Blueprint $t) => $t->dropColumn('code'));
    }
};
