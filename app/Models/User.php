<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, HasRoles, Notifiable;

    public const TYPE_STUDENT = 'student';
    public const TYPE_STAFF = 'staff';

    protected $guard_name = 'web';

    protected $fillable = ['name', 'phone', 'email', 'type', 'password', 'phone_verified_at', 'is_active', 'last_login_at'];

    protected $hidden = ['password', 'remember_token'];

    protected $attributes = ['is_active' => true, 'type' => self::TYPE_STUDENT];

    protected function casts(): array
    {
        return [
            'phone_verified_at' => 'datetime',
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'is_active' => 'boolean',
            'password' => 'hashed',
        ];
    }

    public function student(): HasOne
    {
        return $this->hasOne(Student::class);
    }

    public function scopes(): HasMany
    {
        return $this->hasMany(StaffScope::class);
    }

    /**
     * The super admin may approve anything, including what they prepared, requested or enrolled themselves.
     * Everyone else needs a second person. A self-approval is marked in the audit log.
     */
    public function canApproveOwn(): bool
    {
        return $this->hasRole('super_admin');
    }

    public function isStaff(): bool
    {
        return $this->type === self::TYPE_STAFF;
    }

    /** LGA ids this staff member may see. Null means statewide (no restriction). */
    public function scopedLgaIds(): ?array
    {
        if ($this->hasAnyRole(['super_admin', 'supervisor', 'executive', 'import_officer', 'finance_officer'])) {
            return null;
        }
        $ids = $this->scopes()->whereNotNull('lga_id')->pluck('lga_id')->all();

        return $ids ?: null;
    }

    public function scopedCentreIds(): ?array
    {
        if ($this->hasAnyRole(['super_admin', 'supervisor'])) {
            return null;
        }
        $ids = $this->scopes()->whereNotNull('verification_centre_id')->pluck('verification_centre_id')->all();

        return $ids ?: null;
    }
}
