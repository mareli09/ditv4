<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class WebsiteContent extends Model
{
    use HasFactory;

    protected $fillable = ['key', 'value'];

    /**
     * URL for a stored CMS image value: a full URL, a bundled image under public/images/, or an upload in storage.
     */
    public static function mediaUrl(?string $value): ?string
    {
        if (blank($value)) {
            return null;
        }
        if (str_starts_with($value, 'http://') || str_starts_with($value, 'https://')) {
            return $value;
        }

        return str_starts_with($value, 'images/') ? asset($value) : asset('storage/' . ltrim($value, '/'));
    }
}