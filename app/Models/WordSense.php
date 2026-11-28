<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class WordSense extends Model
{
    use HasFactory;

    public const STATUS_AI_SUGGESTED = 'ai_suggested';
    public const STATUS_CONFIRMED = 'confirmed';
    public const STATUS_REJECTED = 'rejected';

    public const LEARNING_ORIGIN_READING = 'reading';
    public const LEARNING_ORIGIN_NON_READING = 'non_reading';
    public const LEARNING_ORIGIN_LEGACY_UNKNOWN = 'legacy_unknown';

    protected $fillable = [
        'user_id',
        'language',
        'language_id',
        'word_id',
        'encountered_word_id',
        'lemma',
        'surface_form',
        'pos',
        'sense_key',
        'sense_zh',
        'sense_en',
        'aliases_zh',
        'collocations',
        'understanding_aid',
        'example_sentence_en',
        'example_sentence_zh',
        'source_text_id',
        'source_chapter_id',
        'sentence_id',
        'sentence_hash',
        'is_context_specific',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'aliases_zh' => 'array',
            'collocations' => 'array',
            'understanding_aid' => 'array',
            'is_context_specific' => 'boolean',
            'learning_started_at' => 'datetime',
        ];
    }

    public function reviewCard()
    {
        return $this->hasOne(ReviewCard::class, 'target_id')
            ->where('target_type', ReviewCard::TARGET_SENSE)
            ->whereExists(function ($query) {
                $query->selectRaw('1')
                    ->from('word_senses as matching_sense')
                    ->whereColumn('matching_sense.id', 'review_cards.target_id')
                    ->whereColumn('matching_sense.user_id', 'review_cards.user_id')
                    ->whereColumn('matching_sense.language_id', 'review_cards.language_id');
            });
    }

    public function learningStartedSourceOccurrence()
    {
        return $this->belongsTo(WordSenseOccurrence::class, 'learning_started_source_occurrence_id');
    }

    public function tags()
    {
        return $this->belongsToMany(
            WordSenseTag::class,
            'word_sense_tag_assignments',
            'word_sense_id',
            'word_sense_tag_id',
        )->withTimestamps();
    }

    public function mediaReferences()
    {
        return $this->hasMany(MediaReference::class);
    }
}
