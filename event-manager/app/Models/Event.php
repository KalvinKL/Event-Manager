<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Event extends Model
{
    protected $fillable = [
        'organizer_id',
        'title',
        'description',
        'start_date',
        'end_date',
        'registration_opens_at',
        'registration_closes_at',
        'location',
        'city',
        'category',
        'image',
        'status',
        'max_attendees',
        'is_featured',
    ];

    protected $casts = [
        'start_date' => 'datetime',
        'end_date' => 'datetime',
        'registration_opens_at' => 'datetime',
        'registration_closes_at' => 'datetime',
        'max_attendees' => 'integer',
        'is_featured' => 'boolean',
    ];

    public function registrations(): HasMany
    {
        return $this->hasMany(Registration::class);
    }

    public function organizer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'organizer_id');
    }

    public function scannerLinks(): HasMany
    {
        return $this->hasMany(ScannerLink::class);
    }

    public function getRegisteredCountAttribute(): int
    {
        return $this->registrations()->where('status', '!=', 'cancelled')->count();
    }

    public function getCheckedInCountAttribute(): int
    {
        return $this->registrations()->where('status', 'checked_in')->count();
    }

    public function hasAvailableSlots(): bool
    {
        if (! $this->max_attendees) {
            return true;
        }

        return $this->registered_count < $this->max_attendees;
    }

    public function isRegistrationOpen(): bool
    {
        $now = now();
        $opensAt = $this->registration_opens_at ?? $now;
        $closesAt = $this->registration_closes_at ?? $this->start_date;

        return $now->greaterThanOrEqualTo($opensAt)
            && $now->lessThan($closesAt)
            && $now->lessThan($this->start_date);
    }
}
