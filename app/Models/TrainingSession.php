<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class TrainingSession extends Model
{
    use HasFactory;

    protected $fillable = [
        'session_number',
        'title',
        'slug',
        'trainer',
        'duration_minutes',
        'category',
        'video_url',
        'audio_url',
        'slides_pdf_url',
        'summary',
        'key_takeaways',
        'session_date',
        'is_members_only',
    ];

    protected $casts = [
        'session_date' => 'date',
        'is_members_only' => 'boolean',
        'key_takeaways' => 'array',
    ];
}

