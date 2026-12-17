<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'customer_key',
    'contacted_on',
    'contacted_by',
])]
class CustomerWashReminder extends Model
{
    public function contactor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'contacted_by')->withTrashed();
    }

    protected function casts(): array
    {
        return [
            'contacted_on' => 'date:Y-m-d',
        ];
    }
}
