<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CentralParticipant extends Model
{
    protected $fillable = [
        'training_id',
        'dni',
        'full_name',
        'names',
        'paternal_surname',
        'maternal_surname',
    ];

    public function training(): BelongsTo
    {
        return $this->belongsTo(CentralTraining::class, 'training_id');
    }

    public function certificates(): HasMany
    {
        return $this->hasMany(CentralCertificate::class, 'participant_id');
    }
}
