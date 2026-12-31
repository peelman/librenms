<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('alert_transport_messages', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('transport_id');
            $table->unsignedInteger('alert_id');
            $table->unsignedInteger('fault_id')->nullable();
            $table->text('open_faults');
            $table->string('channel', 64);
            $table->string('message_id', 64);
            $table->tinyInteger('state');
            $table->mediumText('content');
            $table->timestamps();

            $table->index(['channel', 'message_id']);
            $table->foreign('transport_id')->references('transport_id')->on('alert_transports')->cascadeOnDelete();
            $table->foreign('alert_id')->references('id')->on('alerts')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('alert_transport_messages');
    }
};
