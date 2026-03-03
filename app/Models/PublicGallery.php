<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PublicGallery extends Model
{
    use HasFactory;

    protected $table = 'public_gallery';

    protected $fillable = [
        'user_name',
        'user_email',
        'user_image',
        'media_type',
        'media_url',
        'timestamp',
    ];
}
