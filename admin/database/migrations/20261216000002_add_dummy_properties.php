<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Adds three DUMMY draft properties for testing: one marriage hall and two tourist
 * huts (Gulmarg and Pahalgam). Drafts are not shown on the public site. Replace the
 * placeholder values in the admin, then publish.
 */
final class AddDummyProperties extends AbstractMigration
{
    private const SLUGS = ['dummy-marriage-hall', 'dummy-hut-gulmarg', 'dummy-hut-pahalgam'];

    public function up(): void
    {
        $now = date('Y-m-d H:i:s');

        $this->table('properties')->insert([
            [
                'title' => 'DUMMY Marriage Hall',
                'slug' => 'dummy-marriage-hall',
                'type' => 'marriage_hall',
                'district' => 'Srinagar',
                'address' => 'Placeholder address, Srinagar',
                'map_url' => null,
                'description' => 'Placeholder description. Replace before publishing.',
                'price_per_day' => 10000.00,
                'capacity' => 200,
                'amenities' => json_encode(['Parking', 'Power Backup'], JSON_THROW_ON_ERROR),
                'is_available' => 1,
                'unavailable_reason' => null,
                'min_stay_days' => 1,
                'max_stay_days' => 3,
                'advance_booking_days' => 90,
                'maintenance_days' => 1,
                'status' => 'draft',
                'created_by' => null,
                'updated_by' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'title' => 'DUMMY Tourist Hut Gulmarg',
                'slug' => 'dummy-hut-gulmarg',
                'type' => 'tourist_hut',
                'district' => 'Baramulla',
                'address' => 'Placeholder address, Gulmarg',
                'map_url' => null,
                'description' => 'Placeholder description. Replace before publishing.',
                'price_per_day' => 4000.00,
                'capacity' => 6,
                'amenities' => json_encode(['Heating'], JSON_THROW_ON_ERROR),
                'is_available' => 1,
                'unavailable_reason' => null,
                'min_stay_days' => 1,
                'max_stay_days' => 5,
                'advance_booking_days' => 60,
                'maintenance_days' => 1,
                'status' => 'draft',
                'created_by' => null,
                'updated_by' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'title' => 'DUMMY Tourist Hut Pahalgam',
                'slug' => 'dummy-hut-pahalgam',
                'type' => 'tourist_hut',
                'district' => 'Anantnag',
                'address' => 'Placeholder address, Pahalgam',
                'map_url' => null,
                'description' => 'Placeholder description. Replace before publishing.',
                'price_per_day' => 3500.00,
                'capacity' => 6,
                'amenities' => json_encode(['Heating'], JSON_THROW_ON_ERROR),
                'is_available' => 1,
                'unavailable_reason' => null,
                'min_stay_days' => 1,
                'max_stay_days' => 5,
                'advance_booking_days' => 60,
                'maintenance_days' => 1,
                'status' => 'draft',
                'created_by' => null,
                'updated_by' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ])->saveData();
    }

    public function down(): void
    {
        $this->execute(
            "DELETE FROM properties WHERE slug IN ('" . implode("','", self::SLUGS) . "') AND status = 'draft'"
        );
    }
}
