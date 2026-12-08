<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SentimentAnnotation extends Model
{
    protected $fillable = ['sentiment_annotation_item_id', 'annotator_id', 'label'];

    public function item()
    {
        return $this->belongsTo(SentimentAnnotationItem::class, 'sentiment_annotation_item_id');
    }
}
