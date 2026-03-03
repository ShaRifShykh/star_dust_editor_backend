<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('public_gallery', function (Blueprint $table) {
            $table->id();
            $table->string('user_name', 100);
            $table->string('user_email', 150);
            $table->longText('user_image')->nullable(); // base64 or image URL
            $table->enum('media_type', ['image', 'gif', 'video']);
            $table->longText('media_url'); // path or base64 string
            $table->unsignedBigInteger('timestamp');
            $table->timestamps(); // includes created_at & updated_at
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('public_gallery');
    }
};
