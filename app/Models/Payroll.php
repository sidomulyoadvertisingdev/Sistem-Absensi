<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Payroll extends Model
{
    protected $fillable = ['user_id', 'bulan', 'tahun', 'total_gaji', 'status', 'paid_at', 'paid_by', 'details'];

    protected $casts = [
        'total_gaji' => 'decimal:2',
        'paid_at' => 'datetime',
        'details' => 'array',
    ];

    public function scopeForPeriod(Builder $query, string $period): Builder
    {
        [$year, $month] = explode('-', $period);

        return $query->where('tahun', (int) $year)->where('bulan', (int) $month);
    }

    public function payer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'paid_by');
    }
}
