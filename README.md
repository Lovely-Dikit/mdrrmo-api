# mdrrmo-emergency-api

PHP API for the MDRRMO Emergency Reporting Module.

## Durable incident photo storage

Incident images are stored as PostgreSQL `BYTEA` data in
`public.incident_photos`, linked to `public.emergency_incidents.incident_id`.
This uses the existing Render PostgreSQL database and does not depend on the
container filesystem or a Render Persistent Disk.

Before deploying the photo-enabled API, apply
`migrations/001_create_incident_photos.sql` to the same PostgreSQL database
referenced by the Render service's `DATABASE_URL`. The migration creates a
new table only; it does not update, delete, or recreate existing incident rows.

The upload endpoint accepts one optional file in the `photo` multipart field,
limited to 5 MiB and validated by MIME sniffing as JPEG, PNG, WEBP, or GIF.
Successful submissions include `incident_id`, `photo_url`, and `photo_path`.
Retrieve an image with:

```
GET /api/incidents/photo.php?incident_id=123
```

Incident listings also include `photo_url` (null when no photo exists).

The photo endpoint currently serves images publicly, consistent with the
existing public incident-list API. Do not store sensitive or identifying
photographs unless public access is approved by the MDRRMO.
