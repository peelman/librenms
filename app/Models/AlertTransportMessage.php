<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A message a transport posted for an alert that is still open, so it can be updated later.
 *
 * @property int $id
 * @property int $transport_id
 * @property int $alert_id
 * @property int|null $fault_id only set when the message is about a single fault
 * @property list<int> $open_faults faults that were open when the message was last updated
 * @property string $channel
 * @property string $message_id
 * @property int $state
 * @property array{title: string|null, text: string, status?: string|null} $content
 */
class AlertTransportMessage extends Model
{
    protected $fillable = [
        'transport_id',
        'alert_id',
        'fault_id',
        'open_faults',
        'channel',
        'message_id',
        'state',
        'content',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'open_faults' => 'array',
            'content' => 'array',
        ];
    }

    /**
     * @param  Builder<AlertTransportMessage>  $query
     * @return Builder<AlertTransportMessage>
     */
    protected function scopePostedAs(Builder $query, string $channel, string $message_id): Builder
    {
        return $query->where('channel', $channel)->where('message_id', $message_id);
    }

    /**
     * @return BelongsTo<AlertTransport, $this>
     */
    public function transport(): BelongsTo
    {
        return $this->belongsTo(AlertTransport::class, 'transport_id', 'transport_id');
    }

    /**
     * @return BelongsTo<Alert, $this>
     */
    public function alert(): BelongsTo
    {
        return $this->belongsTo(Alert::class, 'alert_id', 'id');
    }
}
