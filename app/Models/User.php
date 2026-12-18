<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Hash;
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
            'must_change_password' => 'boolean',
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

    public static function normalizePhone(?string $phone): string
    {
        return preg_replace('/[\s\-\(\)]+/', '', (string) $phone);
    }

    /**
     * Phone numbers on file for this account: its own and its staff or
     * guardian profile's, as stored and without spaces or dashes.
     *
     * @return list<string>
     */
    public function phoneNumbersOnFile(): array
    {
        $stored = array_filter([
            $this->phone,
            Staff::withoutSchoolScope()->where('user_id', $this->id)->value('phone'),
            Guardian::withoutSchoolScope()->where('user_id', $this->id)->value('phone'),
        ]);

        $phones = [];
        foreach ($stored as $phone) {
            $phones[] = trim($phone);
            $phones[] = self::normalizePhone($phone);
        }

        return array_values(array_unique(array_filter($phones)));
    }

    /** Whether $plain (e.g. a password just typed) is one of this account's phone numbers. */
    public function isPhoneNumber(string $plain): bool
    {
        $plain = self::normalizePhone($plain);

        return $plain !== '' && in_array($plain, array_map([self::class, 'normalizePhone'], $this->phoneNumbersOnFile()), true);
    }

    /**
     * Whether the stored password is still one of this account's phone
     * numbers (the old default). One hash check per number, so not cheap.
     */
    public function passwordIsPhoneNumber(): bool
    {
        foreach ($this->phoneNumbersOnFile() as $phone) {
            if (Hash::check($phone, $this->password)) {
                return true;
            }
        }

        return false;
    }


    // app/Models/User.php
public function guardian()
{
    return $this->hasOne(Guardian::class);
}

    
}
