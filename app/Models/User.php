<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\UserRole;
use App\Models\Concerns\LogsModelActivity;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Passport\Contracts\OAuthenticatable;
use Laravel\Passport\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable implements FilamentUser, OAuthenticatable
{
    use HasApiTokens;

    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasFactory;

    use HasRoles;
    use LogsModelActivity;
    use Notifiable;

    /**
     * Roles and permissions live on the web guard. Pin it so Passport (api guard) requests,
     * such as MCP tool calls, check the same permissions as the admin panel.
     */
    protected string $guard_name = 'web';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
    ];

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
            'password' => 'hashed',
        ];
    }

    public function canAccessPanel(Panel $panel): bool
    {
        if (app()->isProduction()) {
            return $this->hasAnyRole([
                UserRole::SuperAdmin->value,
                UserRole::Editor->value,
            ]);
        }

        return $this->hasAnyRole(UserRole::panelAccessRoles());
    }

    public function spks()
    {
        return $this->hasMany(Spk::class);
    }

    public function customDocs()
    {
        return $this->hasMany(CustomDoc::class);
    }

    /**
     * @return array<int, string>
     */
    protected function activityLogExceptAttributes(): array
    {
        return array_merge([
            'created_at',
            'updated_at',
            'deleted_at',
        ], [
            'password',
            'remember_token',
        ]);
    }
}
