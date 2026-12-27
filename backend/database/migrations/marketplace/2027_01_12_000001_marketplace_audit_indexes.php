<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Índices de la auditoría del marketplace (medidos con 200 000 listings): el listado público
 * (status + created_at DESC) pasa de ~9 ms a ~0,4 ms; el resto sirve al límite diario por vendedor, a
 * "mis compras/ventas" y al expirador (marketplace:expire).
 */
return new class extends Migration
{
    public function down() : void
    {
        Schema::table('marketplace_listings', function(Blueprint $table) {
            $table->dropIndex('idx_listings_status_created');
            $table->dropIndex('idx_listings_seller_created');
            $table->dropIndex('idx_listings_status_expires');
        });
        Schema::table('marketplace_orders', function(Blueprint $table) {
            $table->dropIndex('idx_orders_buyer_created');
            $table->dropIndex('idx_orders_status_created');
        });
        Schema::table('escrows', function(Blueprint $table) {
            $table->dropIndex('idx_escrows_status_expires');
            $table->dropIndex('idx_escrows_seller_status_created');
        });
    }

    public function up() : void
    {
        Schema::table('marketplace_listings', function(Blueprint $table) {
            $table->index(['status', 'created_at'], 'idx_listings_status_created');
            $table->index(['seller_id', 'created_at'], 'idx_listings_seller_created');
            $table->index(['status', 'expires_at'], 'idx_listings_status_expires');
        });

        Schema::table('marketplace_orders', function(Blueprint $table) {
            $table->index(['buyer_id', 'created_at'], 'idx_orders_buyer_created');
            $table->index(['status', 'created_at'], 'idx_orders_status_created');
        });

        Schema::table('escrows', function(Blueprint $table) {
            $table->index(['status', 'expires_at'], 'idx_escrows_status_expires');
            $table->index(['seller_id', 'status', 'created_at'], 'idx_escrows_seller_status_created');
        });
    }
};
