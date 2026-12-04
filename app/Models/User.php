<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\UserRole;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable(['school_id', 'name', 'email', 'parent_email', 'password', 'role', 'student_identifier', 'student_password_required', 'student_login_restricted', 'student_login_schedule_id', 'grade_level', 'email_verified_at', 'is_active', 'approved_at', 'approved_by', 'last_login_at'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    public const OPERATOR_SSO_MESSAGE = 'Operator sekolah hanya dapat masuk melalui akun Admin Sudin di admin.sudindikju2.com.';

    public function requiresAdminSso(): bool
    {
        return $this->role === UserRole::Operator;
    }

    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, SoftDeletes;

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
            'role' => UserRole::class,
            'grade_level' => 'integer',
            'is_active' => 'boolean',
            'student_password_required' => 'boolean',
            'student_login_restricted' => 'boolean',
            'student_login_schedule_id' => 'integer',
            'approved_at' => 'datetime',
            'last_login_at' => 'datetime',
        ];
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    public function loginSchedule(): BelongsTo
    {
        return $this->belongsTo(AssessmentSchedule::class, 'student_login_schedule_id');
    }

    public function authoredQuestions(): HasMany
    {
        return $this->hasMany(Question::class, 'author_id');
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(Attempt::class);
    }

    public function questionVerifications(): HasMany
    {
        return $this->hasMany(QuestionVerification::class, 'verifier_id');
    }

    public function chatRoom(): HasOne
    {
        return $this->hasOne(ChatRoom::class, 'student_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(self::class, 'approved_by');
    }

    public function canReadAdminData(): bool
    {
        return $this->hasRole(UserRole::Admin, UserRole::SubAdmin);
    }

    public function hasRole(UserRole ...$roles): bool
    {
        return in_array($this->role, $roles, true);
    }
}
