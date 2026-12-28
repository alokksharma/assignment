<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ApiLanguage extends Model
{
    use HasFactory;

    public $timestamps = false;

    protected $guarded = [];

    public function language()
    {
        return $this->belongsTo(Language::class, 'language_id');
    }

    public function project()
    {
        return $this->belongsTo(Project::class, 'api_id');
    }
}
