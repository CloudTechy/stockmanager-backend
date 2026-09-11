<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateIdempotencyKeysTable extends Migration
{
    public function up()
    {
        Schema::create('idempotency_keys', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('key');
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->string('endpoint');
            $table->string('payload_hash')->nullable();
            $table->text('response_body')->nullable();
            $table->string('status')->default('processing');
            $table->timestamps();

            $table->unique(['key', 'user_id', 'endpoint']);
        });
    }

    public function down()
    {
        Schema::dropIfExists('idempotency_keys');
    }
}
