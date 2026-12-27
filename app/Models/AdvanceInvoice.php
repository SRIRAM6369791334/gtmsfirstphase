<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class AdvanceInvoice extends Model
{
    protected $casts = ['details' => 'array', 'invoice_date' => 'date'];
    protected $hidden = ['seal'];

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    // Called only within the transaction that inserts the invoice.
    public static function allocateNumber(): string
    {
        $year = today()->year;
        DB::table('advance_invoice_sequences')->insertOrIgnore(['year' => $year, 'last_number' => 0]);
        $row = DB::table('advance_invoice_sequences')->where('year', $year);
        $row->increment('last_number');
        return sprintf('ADV-%d-%04d', $year, $row->value('last_number'));
    }

    public static function totals(array $items, string $mode, float $rate): array
    {
        $sum = array_sum(array_map(fn ($i) => (int) round($i['amount'] * 100), $items));
        $rate = $mode === 'off' ? 0 : $rate;
        $net = $mode === 'inclusive' ? (int) round($sum * 100 / (100 + $rate)) : $sum;
        $tax = $mode === 'inclusive' ? $sum - $net : (int) round($net * $rate / 100);
        // Allocate the inclusive tax across rows without losing paise.
        $running = $allocated = 0;
        foreach ($items as &$item) {
            $running += (int) round($item['amount'] * 100);
            $target = (int) round($running * $net / $sum);
            $item['net'] = ($target - $allocated) / 100;
            $allocated = $target;
        }
        return ['items' => $items, 'subtotal' => $net / 100, 'gst_amount' => $tax / 100,
            'gst_rate' => $rate, 'grand_total' => ($net + $tax) / 100, 'entered' => $sum / 100];
    }

    public function document(bool $printing): object
    {
        $doc = (object) $this->details;
        $doc->id = $this->id;
        $doc->invoice_no = $this->invoice_no;
        $doc->invoice_date = $this->invoice_date;
        $doc->amount_in_words = null;
        $doc->items = collect($doc->items)->map(function ($row) use ($printing) {
            $row += ['service_title' => null, 'item_ref' => null, 'sac_code' => null];
            $row['bullets'] = array_values(array_filter(array_map('trim', [
                $row['service_title'] ?? '', $row['item_ref'] ?? '',
                ...preg_split('/\R/', $row['description_bullets']),
            ]), 'strlen'));
            if ($printing) {
                $row['amount'] = $row['net'];
            }
            return (object) $row;
        });
        return $doc;
    }
}
