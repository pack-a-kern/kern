<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Kern\Platform\Database\MergedMigrations;

/**
 * The devices that receive a person's notices, and which kinds of notice each person wants there.
 *
 * `notification_devices` is one row per browser that turned notifications on. The push service's
 * address and the two keys are what let a server reach that one browser, so the model encrypts all
 * three; `endpoint_hash` (SHA-256 of the address, which is long and random) finds a device again when
 * it subscribes twice, since ciphertext cannot be compared. `locale` is the language the device turned
 * them on in: what arrives there is written in it.
 *
 * `notification_preferences` holds only the kinds a person turned off or back on; a kind with no row
 * is on.
 *
 * No foreign key to the person: `notifiable` is polymorphic, and the application may have more than
 * one kind of person. `ForgetNotifiable` removes both when a person goes.
 */
return new class () extends Migration {
    public function up(): void
    {
        // Asked only with kern/platform installed: see `../merged-migrations.php`.
        if (class_exists(MergedMigrations::class) && MergedMigrations::ranBefore(__FILE__)) {
            return;
        }

        Schema::create('notification_preferences', static function (Blueprint $table): void {
            // The application's morph key type: a uuid where it uses them, as kern/platform does.
            $table->morphs('notifiable');
            $table->string('type', 64);
            $table->boolean('push_enabled');
            $table->timestampTz('created_at', 0)->nullable();
            $table->timestampTz('updated_at', 0)->nullable();
            $table->primary(['notifiable_type', 'notifiable_id', 'type']);

        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_preferences');
    }
};
