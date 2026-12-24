<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Redacted, encrypted operational transcript visible only through the DIQ admin boundary. */
class DiqBotExchange extends Model
{
    protected $guarded = [];

    protected $casts = ['content' => 'encrypted'];
}
