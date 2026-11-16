<?php

namespace App\Support;

use Illuminate\Http\Request;

class PageSize
{
    /**
     * @return list<int>
     */
    public static function options(): array
    {
        return [10, 25, 50];
    }

    public static function from(Request $request): int
    {
        $size = (int) $request->query('per_page', 10);

        return in_array($size, self::options(), true) ? $size : 10;
    }
}
