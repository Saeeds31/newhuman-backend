<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('shipping_methods')) {
            Schema::create('shipping_methods', function (Blueprint $table) {
                $table->id();
                $table->string('title');
                $table->text('description')->nullable();
                $table->string('pricing_type', 20)->default('fixed'); // fixed | cod | free
                $table->unsignedBigInteger('cost')->default(0);
                $table->unsignedBigInteger('free_shipping_threshold')->nullable();
                $table->string('icon')->nullable();
                $table->boolean('is_active')->default(true);
                $table->integer('sort_order')->default(0);
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('shipping_method_rules')) {
            Schema::create('shipping_method_rules', function (Blueprint $table) {
                $table->id();
                $table->foreignId('shipping_method_id')
                    ->constrained('shipping_methods')
                    ->cascadeOnDelete();
                $table->unsignedBigInteger('province_id')->nullable()->index();
                $table->unsignedBigInteger('city_id')->nullable()->index();
                $table->string('pricing_type', 20)->default('free'); // fixed | cod | free | unavailable
                $table->unsignedBigInteger('cost')->default(0);
                $table->timestamps();
            });
        }

        Schema::table('orders', function (Blueprint $table) {
            if (!Schema::hasColumn('orders', 'shipping_method_id')) {
                $table->unsignedBigInteger('shipping_method_id')->nullable()->after('shipping_address');
            }
            if (!Schema::hasColumn('orders', 'shipping_method_title')) {
                $table->string('shipping_method_title')->nullable()->after('shipping_method_id');
            }
            if (!Schema::hasColumn('orders', 'shipping_pricing_type')) {
                $table->string('shipping_pricing_type', 20)->nullable()->after('shipping_method_title');
            }
            if (!Schema::hasColumn('orders', 'shipping_cost')) {
                $table->unsignedBigInteger('shipping_cost')->default(0)->after('shipping_pricing_type');
            }
            if (!Schema::hasColumn('orders', 'province_id')) {
                $table->unsignedBigInteger('province_id')->nullable()->after('shipping_cost');
            }
            if (!Schema::hasColumn('orders', 'city_id')) {
                $table->unsignedBigInteger('city_id')->nullable()->after('province_id');
            }
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $columns = array_filter([
                Schema::hasColumn('orders', 'shipping_method_id') ? 'shipping_method_id' : null,
                Schema::hasColumn('orders', 'shipping_method_title') ? 'shipping_method_title' : null,
                Schema::hasColumn('orders', 'shipping_pricing_type') ? 'shipping_pricing_type' : null,
                Schema::hasColumn('orders', 'shipping_cost') ? 'shipping_cost' : null,
                Schema::hasColumn('orders', 'province_id') ? 'province_id' : null,
                Schema::hasColumn('orders', 'city_id') ? 'city_id' : null,
            ]);
            if (!empty($columns)) {
                $table->dropColumn($columns);
            }
        });

        Schema::dropIfExists('shipping_method_rules');
        Schema::dropIfExists('shipping_methods');
    }
};