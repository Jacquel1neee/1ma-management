<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use LogicException;

class AcademyPayrollObligationItem extends Model
{
    use BelongsToOrganization;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function () {
            throw new LogicException(
                'Payroll obligation items are immutable.'
            );
        });

        static::deleting(function () {
            throw new LogicException(
                'Payroll obligation items cannot be deleted.'
            );
        });
    }
}
