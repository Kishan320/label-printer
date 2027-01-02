<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'label_batch_id',
    'original_name',
    'position',
    'size_bytes',
    'page_count',
    'label_width_pt',
    'label_height_pt',
    'orientation',
    'normalized',
])]
final class LabelBatchFile extends Model
{
    /**
     * @return BelongsTo<LabelBatch, $this>
     */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(LabelBatch::class, 'label_batch_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'size_bytes' => 'integer',
            'page_count' => 'integer',
            'label_width_pt' => 'float',
            'label_height_pt' => 'float',
            'normalized' => 'boolean',
        ];
    }
}
