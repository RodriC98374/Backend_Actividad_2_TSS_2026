<?php

namespace App\Models;

class IndicatorReview extends Entity
{
    protected $table = 'indicator_reviews';

    protected function casts(): array
    {
        return ['id' => 'string', 'target' => 'float', 'updated_by' => 'integer'];
    }
}
