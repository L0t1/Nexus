<?php

namespace App\Models;

use App\Enums\Platform;
use App\Models\Concerns\BelongsToMerchant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property string $platform see App\Enums\Platform
 * @property string $status active, pending, resolved, archived
 */
class Conversation extends Model
{
    use BelongsToMerchant, HasFactory, SoftDeletes;

    protected $fillable = [
        'merchant_id',
        'channel_id',
        'contact_id',
        'assigned_to',
        'external_thread_id',
        'platform',
        'status',
        'subject',
        'last_message_preview',
        'last_message_at',
        'last_inbound_at',
        'is_unread',
        'unread_count',
        'labels',
    ];

    protected $casts = [
        'labels' => 'array',
        'last_message_at' => 'datetime',
        'last_inbound_at' => 'datetime',
        'is_unread' => 'boolean',
    ];

    // ─── Relationships ────────────────────────────

    /** @return BelongsTo<Contact, $this> */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    /** @return BelongsTo<User, $this> */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    /** @return BelongsTo<Channel, $this> */
    public function channel(): BelongsTo
    {
        return $this->belongsTo(Channel::class);
    }

    /** @return HasMany<Message, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    /** @return HasMany<Order, $this> */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /** @return HasMany<FollowUpLog, $this> */
    public function followUpLogs(): HasMany
    {
        return $this->hasMany(FollowUpLog::class);
    }

    /** @return HasMany<ConversationNote, $this> */
    public function notes(): HasMany
    {
        return $this->hasMany(ConversationNote::class);
    }

    // ─── Scopes ───────────────────────────────────

    public function scopeUnread($query)
    {
        return $query->where('is_unread', true);
    }

    public function scopeActive($query)
    {
        return $query->where('status', 'active');
    }

    public function scopeForPlatform($query, string $platform)
    {
        return $query->where('platform', $platform);
    }

    // ─── Helpers ──────────────────────────────────

    public function markAsRead(): void
    {
        $this->update([
            'is_unread' => false,
            'unread_count' => 0,
        ]);
    }

    public function updateLastMessage(Message $message): void
    {
        if ($message->direction === 'inbound') {
            $this->recordInbound($message);

            return;
        }

        $this->forceFill([
            'last_message_preview' => $this->previewFor($message),
            'last_message_at' => $message->created_at,
            'is_unread' => false,
            'unread_count' => 0,
        ])->save();
    }

    public function recordInbound(Message $message): void
    {
        $this->forceFill([
            'last_message_preview' => $this->previewFor($message),
            'last_message_at' => $message->created_at,
            'last_inbound_at' => $message->created_at,
            'is_unread' => true,
            'unread_count' => (int) $this->unread_count + 1,
        ])->save();
    }

    /**
     * Meta only lets a business reply freely within 24 hours of the
     * customer's last message. Returns null when the channel has no window.
     *
     * @return array{open: bool, closes_at: ?string}|null
     */
    public function replyWindow(): ?array
    {
        $hours = Platform::tryFrom((string) $this->platform)?->replyWindowHours();
        if ($hours === null) {
            return null;
        }

        $closesAt = $this->last_inbound_at?->copy()->addHours($hours);

        return [
            'open' => $closesAt !== null && $closesAt->isFuture(),
            'closes_at' => $closesAt?->toISOString(),
        ];
    }

    private function previewFor(Message $message): string
    {
        if (filled($message->body)) {
            return (string) str($message->body)->limit(100);
        }

        return match ($message->type) {
            'image' => '[Image]',
            'audio' => '[Voice message]',
            'video' => '[Video]',
            'document' => '[Document]',
            'location' => '[Location]',
            'sticker' => '[Sticker]',
            default => '[Message]',
        };
    }
}
