<?php

namespace App\Models;

use Database\Factories\BarangayFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use MatanYadaev\EloquentSpatial\Objects\Point;
use MatanYadaev\EloquentSpatial\Traits\HasSpatial;

/**
 * @property int $id
 * @property string $municipality
 * @property string $key
 * @property string $name
 * @property Point $center
 * @property int $radius_m
 * @property bool $active
 */
class Barangay extends Model
{
    /** @use HasFactory<BarangayFactory> */
    use HasFactory, HasSpatial;

    public $timestamps = false;

    protected $fillable = ['municipality', 'key', 'name', 'center', 'radius_m', 'active'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'center' => Point::class,
            'radius_m' => 'integer',
            'active' => 'boolean',
        ];
    }

    /**
     * @return HasMany<User, $this>
     */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /**
     * @return HasMany<Task, $this>
     */
    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }
}
