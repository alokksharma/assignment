<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ApiCountry extends Model
{
    use HasFactory;

    public $timestamps = false;

    protected $guarded = [];

    public function country()
    {
        return $this->belongsTo(Country::class, 'country_id');
    }

    public function project()
    {
        return $this->belongsTo(Project::class, 'api_id');
    }
}
