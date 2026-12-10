<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ScholarshipProgramme extends Model
{
    protected $fillable = ['name', 'code', 'level', 'budget', 'year', 'session', 'opens_at', 'closes_at', 'is_active', 'eligibility_rules', 'selection_rules', 'settings'];

    protected function casts(): array
    {
        return [
            'opens_at' => 'datetime',
            'closes_at' => 'datetime',
            'is_active' => 'boolean',
            'budget' => 'float',
            'eligibility_rules' => 'array',
            'selection_rules' => 'array',
            'settings' => 'array',
        ];
    }

    public function applications(): HasMany
    {
        return $this->hasMany(Application::class);
    }

    public function documentTypes(): HasMany
    {
        return $this->hasMany(DocumentType::class);
    }

    public const DEFAULT_SELECTION = [
        'jamb_weight' => 60,
        'ssce_weight' => 40,
        'total_awards' => 200,
        'lga_quota' => 'equal', // none | equal | custom
        'lga_quota_custom' => [], // lga_id => places
        // Students already in school applying for the first time, ranked on their CGPA:
        //   shared   — on the same merit list as fresh students (CGPA turned into the same score);
        //   separate — their own number of places, out of total_awards.
        'in_school' => ['mode' => 'shared', 'places' => 0],
        'priorities' => [
            'female' => ['enabled' => false, 'points' => 5],
            'courses' => ['enabled' => false, 'points' => 5, 'list' => ['Medicine and Surgery', 'Nursing Science', 'Pharmacy', 'Medical Laboratory Science']],
            'bauchi_institution' => ['enabled' => false, 'points' => 3],
        ],
    ];

    /** The selection rules with defaults filled in for anything not yet set. */
    public function selectionRules(): array
    {
        $r = array_replace_recursive(self::DEFAULT_SELECTION, $this->selection_rules ?? []);
        if (isset($this->selection_rules['priorities']['courses']['list'])) {
            $r['priorities']['courses']['list'] = array_values($this->selection_rules['priorities']['courses']['list']);
        }
        if (isset($this->selection_rules['lga_quota_custom'])) {
            $r['lga_quota_custom'] = $this->selection_rules['lga_quota_custom'];
        }

        return $r;
    }

    public const LEVELS = ['tertiary' => 'Tertiary (university, polytechnic, college of education)', 'secondary' => 'Secondary school (students from indigent homes)'];

    /** The current programme of a scheme. */
    public static function active(string $level = 'tertiary'): ?self
    {
        return self::where('level', $level)->where('is_active', true)->latest('year')->first();
    }

    public function budgetTopups(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(BudgetTopup::class);
    }
}
