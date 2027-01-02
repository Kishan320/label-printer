<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'id',
    'user_id',
    'output_filename',
    'output_path',
    'output_size_bytes',
    'total_labels',
    'pages_removed',
])]
final class LabelBatch extends Model
{
    use HasUuids;

    public $incrementing = false;

    protected $keyType = 'string';

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return HasMany<LabelBatchFile, $this>
     */
    public function files(): HasMany
    {
        return $this->hasMany(LabelBatchFile::class)->orderBy('position');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'output_size_bytes' => 'integer',
            'total_labels' => 'integer',
            'pages_removed' => 'integer',
        ];
    }
}
