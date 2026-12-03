-- Add durable incident photo storage without altering existing incident rows.
-- The incident_id column is created with the exact type used by the existing table.
DO $migration$
DECLARE
    incident_id_type text;
BEGIN
    SELECT format_type(a.atttypid, a.atttypmod)
      INTO incident_id_type
      FROM pg_attribute a
     WHERE a.attrelid = 'public.emergency_incidents'::regclass
       AND a.attname = 'incident_id'
       AND a.attnum > 0
       AND NOT a.attisdropped;

    IF incident_id_type IS NULL THEN
        RAISE EXCEPTION 'Could not determine public.emergency_incidents.incident_id type';
    END IF;

    IF to_regclass('public.incident_photos') IS NULL THEN
        EXECUTE format(
            'CREATE TABLE public.incident_photos (
                photo_id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                incident_id %s NOT NULL UNIQUE
                    REFERENCES public.emergency_incidents(incident_id)
                    ON DELETE CASCADE,
                storage_key TEXT NOT NULL UNIQUE,
                mime_type VARCHAR(64) NOT NULL
                    CHECK (mime_type IN (''image/jpeg'', ''image/png'', ''image/webp'', ''image/gif'')),
                original_filename VARCHAR(255) NOT NULL,
                file_size INTEGER NOT NULL
                    CHECK (file_size > 0 AND file_size <= 5242880),
                photo_data BYTEA NOT NULL,
                created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
            )',
            incident_id_type
        );
    END IF;
END
$migration$;

CREATE INDEX IF NOT EXISTS idx_incident_photos_incident_id
    ON public.incident_photos (incident_id);
