<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscriptions', function (Blueprint $table): void {
            $table->id();
            $table->string('status');
            $table->boolean('access')->default(true);
            $table->integer('period')->default(0);
            $table->dateTime('trial_ends_at')->nullable();
        });

        Schema::create('renewal_charges', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('subscription_id');
            $table->integer('period');
            $table->string('charged_while');
        });
    }
};
