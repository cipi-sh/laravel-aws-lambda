<?php

namespace App\Models;

use App\Support\Runtime;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

class Visit extends Model
{
    protected $fillable = [
        'runtime',
        'instance',
        'cold_start',
        'function_version',
        'host',
        'path',
    ];

    protected function casts(): array
    {
        return [
            'cold_start' => 'boolean',
        ];
    }

    public static function record(Request $request): self
    {
        $runtime = Runtime::describe();

        return self::create([
            'runtime' => $runtime['where'],
            'instance' => (string) $runtime['instance'],
            'cold_start' => (bool) $runtime['cold_start'],
            'function_version' => $runtime['version'] ?? null,
            'host' => mb_substr($request->getHost(), 0, 255),
            'path' => mb_substr('/'.ltrim($request->path(), '/'), 0, 255),
        ]);
    }
}
