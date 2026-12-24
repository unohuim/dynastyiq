<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Audited fixed bot controls; never a general-purpose terminal command. */
class DiqBotControl extends Model
{
    protected $guarded = [];

    protected $casts = ['result' => 'array'];

    /** A crashed control request must not look as if it is still executing forever. */
    public function toArray(): array
    {
        $data = parent::toArray();
        if ($this->status === 'running' && $this->updated_at?->lt(now()->subMinutes(2))) {
            $data['status'] = 'unknown';
            $data['error'] = 'The operation stopped reporting. Refresh observed status before retrying.';
        }

        return $data;
    }
}
