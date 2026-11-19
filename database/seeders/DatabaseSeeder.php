<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call([

            PermissionsSeeder::class,

            RolesSeeder::class,

            RolePermissionSeeder::class,

            AdminSeeder::class,
            CategorySeeder::class,
            SubCategorySeeder::class,
            LocationDataSeeder::class,
            CouponSeeder::class,
            BloggerSeeder::class,
            UserSeeder::class,
            StoreSeeder::class,
            VariantSeeder::class,
            ProductSeeder::class,
            OrderSeeder::class,
            OrderReturnSeeder::class,
            PagesSeeder::class,
            ContactMessagesSeeder::class,
            NotificationSeeder::class,
            DemoVendorDashboardSeeder::class,
        ]);

    }
}
