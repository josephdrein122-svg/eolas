<?php

namespace App\Services\Rating;

interface ProductRater
{
    public function code(): string;

    /**
     * @param  array<string, mixed>  $answers
     */
    public function quote(array $answers): RatingResult;
}
