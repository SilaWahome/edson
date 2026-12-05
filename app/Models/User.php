<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'email',
        'norland_member_id',
        'rank',
        'status',
        'placement_leg',
        'personal_pv',
        'group_pv',
        'left_leg_pv',
        'right_leg_pv',
        'accumulated_bonus',
        'parent_id',
        'norland_token',
        'join_date',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'norland_token',
        'remember_token',
    ];

    /**
     * The direct sponsor / upline parent of this member.
     */
    public function parent()
    {
        return $this->belongsTo(User::class, 'parent_id');
    }

    /**
     * Immediate direct downline children.
     */
    public function children()
    {
        return $this->hasMany(User::class, 'parent_id');
    }

    /**
     * Recursive eager-loading relationship for the whole downline sub-tree.
     */
    public function downline()
    {
        return $this->children()->with('downline');
    }

    /**
     * Format node and its descendants into a clean JSON-serializable hierarchical structure.
     */
    public function toHierarchyArray(): array
    {
        return [
            'id' => $this->norland_member_id,
            'db_id' => $this->id,
            'name' => $this->name,
            'rank' => $this->rank ?? 'Member',
            'status' => $this->status ?? 'Active',
            'sponsor' => $this->parent ? $this->parent->name : 'Norland International HQ',
            'placement_leg' => $this->placement_leg ?? 'Direct',
            'ppv' => (int) ($this->personal_pv ?? 0),
            'gpv' => (int) ($this->group_pv ?? 0),
            'leftPv' => (int) ($this->left_leg_pv ?? 0),
            'rightPv' => (int) ($this->right_leg_pv ?? 0),
            'earnings' => '$' . number_format($this->accumulated_bonus ?? 0, 2),
            'directCount' => $this->children()->count(),
            'teamCount' => $this->countTotalDownline(),
            'joinDate' => $this->join_date ? $this->join_date : $this->created_at->format('Y-m-d'),
            'children' => $this->children->map(function ($child) {
                return $child->toHierarchyArray();
            })->values()->toArray(),
        ];
    }

    /**
     * Calculate total downline count recursively.
     */
    public function countTotalDownline(): int
    {
        $count = $this->children->count();
        foreach ($this->children as $child) {
            $count += $child->countTotalDownline();
        }
        return $count;
    }
}

