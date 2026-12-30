<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('api_countries', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('country_id')->nullable()->index();
            $table->unsignedBigInteger('api_id')->nullable()->index();
            $table->string('api_country_id', 100)->index();

            $table->unique(['api_id', 'api_country_id'], 'api_countries_api_id_api_country_id_unique');
        });

        Schema::create('api_languages', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('language_id')->nullable()->index();
            $table->unsignedBigInteger('api_id')->nullable()->index();
            $table->string('api_language_id', 100)->index();
            $table->unique(['api_id', 'api_language_id'], 'api_languages_api_id_api_language_id_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('api_languages');
        Schema::dropIfExists('api_countries');
    }
};
