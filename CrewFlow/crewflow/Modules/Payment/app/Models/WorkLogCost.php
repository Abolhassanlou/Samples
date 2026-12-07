<?php

namespace Modules\Payment\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** An extra cost on an approved shift (bonus, ...), on top of its hourly / fixed cost and transport. */
class WorkLogCost extends Model
{
    protected $table = 'work_log_costs';

    protected $fillable = ['work_log_id', 'label', 'amount'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2'];
    }

    public function workLog(): BelongsTo
    {
        return $this->belongsTo(WorkLog::class);
    }
}
