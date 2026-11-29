<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PlanterProfile extends Model
{
    use \App\Models\Concerns\NormalizesPlanterCode;

    use HasFactory;

    protected $table = 'planter_profiles';

    protected $fillable = [
        'planter_code',
        'planter_name',
        // Printed on the planter's Check Vouchers in place of the planter's name
        'authorized_person',
        'contact_number',
        'address',
        'area_location',
        'total_area',
        'status',
        'membership_date',
        'notes',
        'crop_year',
    ];

    protected $casts = [
        'membership_date' => 'date',
    ];

    /**
     * Authorized persons of these planters, keyed by planter key (leading zeros ignored)
     *
     * @return array<string, string>
     */
    public static function authorizedPersons(iterable $planterCodes): array
    {
        $keys = collect($planterCodes)->map(fn ($c) => \App\Services\PlanterProfileSync::key((string) $c))->filter()->unique()->flip();
        if ($keys->isEmpty()) {
            return [];
        }
        return static::whereNotNull('authorized_person')->where('authorized_person', '!=', '')
            ->get(['planter_code', 'authorized_person'])
            ->mapWithKeys(fn ($p) => [\App\Services\PlanterProfileSync::key($p->planter_code) => trim($p->authorized_person)])
            ->filter(fn ($name, $key) => $keys->has($key))
            ->all();
    }

    public function loans()
    {
        return $this->hasMany(Loan::class, 'planter_code', 'planter_code');
    }

    public function cashAdvances()
    {
        return $this->hasMany(CashAdvance::class, 'planter_code', 'planter_code');
    }
}