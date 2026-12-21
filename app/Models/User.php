<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Traits\HasRoles;
use App\Models\Concerns\BelongsToSchool;


/**
 * @mixin \Spatie\Permission\Traits\HasRoles
 */
class User extends Authenticatable
{
    use BelongsToSchool;

    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasRoles, HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'school_id', 'is_super_admin',
        'name', 'email', 'password',
        'first_name', 'last_name', 'phone',
        'department_id', 'position', 'photo', 'role',
        'fee_bank', // the bank whose fee payments this accountant handles (App\Support\FeeBanks)
    ];

// Optional: helper for full name
public function getFullNameAttribute(): string
{
    return "{$this->first_name} {$this->last_name}";
}

// Department relationship
public function department()
{
    return $this->belongsTo(\App\Models\Department::class);
}


public function staffProfile()
{
    return $this->hasOne(\App\Models\Staff::class);
}



public function staff()
{
    return $this->hasOne(\App\Models\Staff::class, 'user_id');
}


public function getProfilePhotoUrlAttribute()
{
    return $this->photo
        ? asset('storage/' . $this->photo)
        : asset('images/default-avatar.png'); // fallback image
}


public function adminlte_image()
{
    return $this->photo
        ? asset('storage/' . $this->photo)
        : asset('images/default-avatar.png');
}

public function adminlte_desc()
{
    return $this->email;
}

public function adminlte_profile_url()
{
    return 'profile';
}












    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password'          => 'hashed',
            'is_super_admin'    => 'boolean',
        ];
    }

    public function signatureDataUri(): ?string
    {
        $disk = Storage::disk('local');

        if (!$this->signature || !$disk->exists($this->signature)) {
            return null;
        }

        return 'data:' . $disk->mimeType($this->signature) . ';base64,' . base64_encode($disk->get($this->signature));
    }

    public function isSuperAdmin(): bool
    {
        return (bool) $this->is_super_admin;
    }


    // app/Models/User.php
public function guardian()
{
    return $this->hasOne(Guardian::class);
}

    
}
