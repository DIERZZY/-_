-- This fixture runs only against a dedicated PostgreSQL performance database.
BEGIN;

DO $$
BEGIN
    IF current_database() NOT LIKE 'poputi_perf_%' THEN
        RAISE EXCEPTION 'A dedicated performance database is required';
    END IF;
END;
$$;

CREATE TEMP TABLE benchmark_trip ON COMMIT DROP AS
SELECT trips.*
FROM trips
WHERE status = 'published' AND starts_at > now() AND stop_count = 3
ORDER BY id
LIMIT 1;

INSERT INTO trips (
    driver_id, vehicle_id, fuel_rate_id, status, offered_seats, stop_count,
    starts_at, ends_at, distance_m, duration_s, revision, route_version,
    quoted_at, geometry, vehicle_snapshot, notes, created_at, updated_at
)
SELECT
    driver_id, vehicle_id, fuel_rate_id, status, offered_seats, stop_count,
    starts_at + interval '1 day' * (i % 90), ends_at + interval '1 day' * (i % 90),
    distance_m, duration_s, revision, route_version, quoted_at, geometry,
    vehicle_snapshot, 'Учебная нагрузка', now(), now()
FROM benchmark_trip CROSS JOIN generate_series(1, 20000) AS series(i);

INSERT INTO trip_stops (trip_id, place_id, position, meeting_point, lat, lng, planned_at)
SELECT trip.id, stop.place_id, stop.position, stop.meeting_point, stop.lat, stop.lng,
       trip.starts_at + (stop.planned_at - base.starts_at)
FROM trips AS trip
CROSS JOIN benchmark_trip AS base
JOIN trip_stops AS stop ON stop.trip_id = base.id
WHERE trip.notes = 'Учебная нагрузка';

INSERT INTO trip_legs (trip_id, position, distance_m, duration_s, price_minor)
SELECT trip.id, leg.position, leg.distance_m, leg.duration_s, leg.price_minor
FROM trips AS trip
CROSS JOIN benchmark_trip AS base
JOIN trip_legs AS leg ON leg.trip_id = base.id
WHERE trip.notes = 'Учебная нагрузка';

COMMIT;
ANALYZE trips;
ANALYZE trip_stops;
ANALYZE trip_legs;
SELECT count(*) AS seeded_trips FROM trips WHERE notes = 'Учебная нагрузка';
