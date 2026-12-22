<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\File;

return new class extends Migration
{
    public function up(): void
    {
        // Force delete the ProfitLossReport.php file
        $filePath = app_path('Filament/Pages/Reports/ProfitLossReport.php');

        if (File::exists($filePath)) {
            File::delete($filePath);
        }

        // Also delete CustomerPaymentsReport.php if it exists
        $customerPaymentsPath = app_path('Filament/Pages/Reports/CustomerPaymentsReport.php');

        if (File::exists($customerPaymentsPath)) {
            File::delete($customerPaymentsPath);
        }
    }

    public function down(): void
    {
        // Cannot rollback file deletion
    }
};
