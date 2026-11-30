<?php

namespace Modules\Users\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Notifications\Notifiable;
use Modules\Wallet\Models\Wallet;
use Laravel\Sanctum\HasApiTokens;
use Modules\Cart\Models\Cart;
use Modules\Products\Models\Certificate;
use Modules\Products\Models\Product;

// use Modules\Users\Database\Factories\UserFactory;

class User extends Authenticatable
{
    use HasFactory, HasApiTokens, Notifiable;

    protected $fillable = [
        'full_name',
        'mobile',
        'password',
        'national_code',
        'birth_date',
        'avatar',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected $casts = [
        'birth_date' => 'date',
    ];

    protected $appends = [
        'avatar_url',
    ];


    public function getDisplayName(): string
    {
        if (!empty($this->full_name)) {
            return $this->full_name;
        }


        return 'کاربر';
    }

    public function roles()
    {
        return $this->belongsToMany(Role::class);
    }

    public function wallet()
    {
        return $this->hasOne(Wallet::class);
    }
    public function certificates()
    {
        return $this->hasMany(Certificate::class);
    }
    public function getPermissionsAttribute()
    {
        return $this->roles
            ->map->permissions
            ->flatten()
            ->pluck('name')
            ->unique()
            ->values()
            ->toArray();
    }

    public function hasPermission($permission)
    {
        return $this->permissions()->contains('name', $permission);
    }
    public static  function dashboardReport()
    {
        return [
            'total_users'     => self::count(),
            'with_wallet'     => self::has('wallet')->count(),
            'without_wallet'  => self::doesntHave('wallet')->count(),
            'today_registered' => self::whereDate('created_at', today())->count(),
        ];
    }

    public function getAvatarUrlAttribute(): ?string
    {
        if (empty($this->avatar)) {
            return null;
        }
        if (preg_match('/^https?:\/\//i', $this->avatar) || str_starts_with($this->avatar, 'data:image/')) {
            return $this->avatar;
        }
        $path = ltrim($this->avatar, '/');
        if (!str_starts_with($path, 'storage_public/')) {
            $path = 'storage_public/' . $path;
        }
        return rtrim(config('app.url') ?: 'https://api.ehsanamirian.com', '/') . '/' . $path;
    }
}