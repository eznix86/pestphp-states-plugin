<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->integer('amount');
        });

        Schema::create('attachments', function (Blueprint $table): void {
            $table->id();
            $table->binary('content');
        });
    }
};
