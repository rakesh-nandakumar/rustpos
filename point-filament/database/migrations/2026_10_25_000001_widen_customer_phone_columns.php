<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A customer with two phone numbers.
 *
 * `customers.phone` has been varchar(20) since the table was created, while
 * every form that writes it has allowed 30 — so anything between the two
 * passed validation and then died at the database:
 *
 *   SQLSTATE[22001] Data too long for column 'phone'
 *     ("077 2108246/ 076 9933120" — 24 characters)
 *
 * A shop writes both numbers in one box because that is what the customer
 * gave them, and the field is free text for exactly that reason. 40 holds two
 * local numbers with a separator and room to breathe.
 *
 * Contacts get the same widening, and their name column the 200 the form has
 * always offered — the identical mismatch, one field along, waiting its turn.
 *
 * The code does not depend on this migration having run: the forms ask the
 * column how much it will take (App\Support\ColumnWidth), so on a database
 * still at 20 they cap at 20 and say so, rather than crashing. The capability
 * — two numbers in the box — arrives when this runs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->string('phone', 40)->change();
        });

        Schema::table('customer_contacts', function (Blueprint $table) {
            $table->string('phone', 40)->change();
            $table->string('name', 200)->change();
        });
    }

    public function down(): void
    {
        // Narrowing truncates, so the data goes first: anything that no longer
        // fits is cut to the old width rather than failing the rollback.
        Schema::table('customers', function (Blueprint $table) {
            $table->string('phone', 20)->change();
        });

        Schema::table('customer_contacts', function (Blueprint $table) {
            $table->string('phone', 20)->change();
            $table->string('name', 150)->change();
        });
    }
};
