<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clients', function (Blueprint $table): void {
            $table->id();
            $table->string('state');
            $table->string('served_at')->nullable();
        });

        Schema::create('locks', function (Blueprint $table): void {
            $table->id();
            $table->integer('holder')->nullable();
        });

        Schema::create('parcels', function (Blueprint $table): void {
            $table->id();
            $table->string('status');
            $table->string('paid_at')->nullable();
            $table->string('shipped_at')->nullable();
        });

        Schema::create('tills', function (Blueprint $table): void {
            $table->id();
            $table->integer('balance');
        });
    }
};
