<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;

class CentralTraining extends Model
{
    protected $fillable = [
        'name',
        'created_by',
    ];

    public function participants(): HasMany
    {
        return $this->hasMany(CentralParticipant::class, 'training_id');
    }

    public function templates(): HasMany
    {
        return $this->hasMany(CentralCertificateTemplate::class, 'training_id');
    }

    public function certificates(): HasManyThrough
    {
        return $this->hasManyThrough(
            CentralCertificate::class,
            CentralParticipant::class,
            'training_id',
            'participant_id',
            'id',
            'id',
        );
    }
}
