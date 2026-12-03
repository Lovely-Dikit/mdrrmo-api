# mdrrmo-emergency-api

PHP 8.3 / Apache API for the MDRRMO Emergency Reporting Module.

## Incident photo uploads

The create endpoint accepts an optional multipart file field named `photo`.
It validates JPEG, PNG, WEBP, and GIF images up to 5 MiB. The image is saved
on a Render Persistent Disk, and the generated filename is written to the
existing `public.emergency_incidents.photo_path` column. No additional
PostgreSQL table or column is required.

The Render service must have a Persistent Disk mounted at:

```
/var/data/incident-photos
```

The Dockerfile sets `INCIDENT_PHOTO_STORAGE_DIR=/var/data/incident-photos`.
Attach the disk at that exact mount path in Render. Without the disk mount,
photo uploads are rejected with HTTP 503; reports without photos continue to
work normally.

Successful submissions return `incident_id`, `photo_path`, and
`photo_url`. Retrieve a photo using:

```
GET /api/incidents/photo.php?incident_id=123
```

Incident list responses include `photo_path` and a `photo_url` when an
incident has a stored photo. The photo endpoint currently serves images
publicly; confirm that public access is approved for incident photographs.
