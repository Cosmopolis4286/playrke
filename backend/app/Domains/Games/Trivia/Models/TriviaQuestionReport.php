<?php

declare(strict_types=1);

namespace App\Domains\Games\Trivia\Models;

use App\Models\BaseModel;
use Illuminate\Database\Eloquent\Model;

/** Reporte de un jugador sobre una pregunta del banco. */
class TriviaQuestionReport extends Model
{
    public const REASONS = ['wrong_answer', 'unclear', 'outdated', 'offensive', 'other'];

    public const UPDATED_AT = null;

    public $incrementing = false;

    protected $casts = ['resolved_at' => 'datetime', 'created_at' => 'datetime'];

    protected $connection = 'pgsql_trivia';

    protected $guarded = [];

    protected $keyType = 'string';

    protected $table = 'trivia_question_reports';

    protected static function booted() : void
    {
        static::creating(function(self $report) : void {
            $report->id ??= BaseModel::generateSnowflakeId();
        });
    }
}
