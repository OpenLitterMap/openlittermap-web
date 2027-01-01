<?php

use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

class CreateDumpsTable extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        // Check if the table exists
        if (Schema::hasTable('dumping')) {
            return;
        }

        Schema::create('dumping', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->integer('small')->unsigned()->nullable();
            $table->integer('medium')->unsigned()->nullable();
            $table->integer('large')->unsigned()->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('dumps');
    }
}
