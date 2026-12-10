# Internal and External API Contracts

## Scope

This document summarizes HTTP routes for integrations, operations, and visualization. Swagger UI describes the read-only API v1 operations for the catalog, inventory, maps, and location history.

## Conventions

- Web routes require an authenticated session unless stated otherwise.
- Ingestion routes use `/api/v1`.
- Exposed identifiers are generally ULIDs.
- Error responses follow Laravel behavior unless explicitly customized.
- Examples are sanitized.

## Interactive API Reference

Open **Support → Documentation → Open Swagger UI**, or open `/docs/api` on the LoraTrack host. For this deployment, use [Swagger UI](https://v1.loratrack.cl/docs/api). The machine-readable contract is at `/docs/openapi.json`.

### Authentication

Use your LoraTrack session in the browser or generate a personal token from **My profile → API tokens**. Choose the API permissions and an expiration date. Leave the date blank for a token without an expiration. Copy the token when it is shown and store it securely. You can revoke it from the same page.

For Swagger, select **Authorize** and paste the token without the `Bearer` prefix. For an HTTP client, send `Authorization: Bearer <personal-token>`. A token always uses the organization where it was created, even if you switch organizations in the browser. Access requires both the permission selected at creation and the same permission in your current membership. Expired tokens, revoked tokens and expired or removed memberships cannot authenticate. These tokens cannot authenticate telemetry webhooks.

```bash
curl --fail-with-body --header "Authorization: Bearer ${LORATRACK_API_TOKEN}" \
  "https://v1.loratrack.cl/api/v1/positions?format=csv" --output positions.csv
```

| Operation | What it returns |
| --- | --- |
| `GET /api/v1/catalog/skus` | SKU codes, their product names, and base units. |
| `GET /api/v1/assets` | Asset IDs, inventory tags, SKU codes, mobility, and last signal. |
| `GET /api/v1/devices` | Registered hardware, technical identifiers, types, and last signal. |
| `GET /api/v1/floor-plans` | Active plan IDs, physical locations, and dimensions. |
| `GET /api/v1/floor-plans/{floorPlan}/map` | Latest positions on the plan, fixed references, and recent BLE detections. |
| `GET /api/v1/assets/{asset}/track` | Up to 1000 positions for an asset in the selected time window. |
| `GET /api/v1/meraki-access-points` | Meraki access points with installation and client activity summaries. |

The four inventory and plan lists accept `q`, `page`, and `per_page`. Use the `id` from the asset or plan list in the corresponding map, track, or export request. The catalog and asset lists use asset-read permission, and the floor-plan and position export routes use map-read permission. Swagger lists the query parameters for each operation.

## Location Export API v1

| Request | Response |
| --- | --- |
| `GET /api/v1/positions` | JSON with `data` and `next_page`. |
| `GET /api/v1/positions?format=csv` | CSV attachment with column headers. |
| `GET /api/v1/positions?scope=static_unit&format=csv` | CSV of positions for individual beacons linked to static assets. |

Use `from` and `to` as inclusive UTC dates in `YYYY-MM-DD` format. They filter by calculation date. The default is the last seven UTC dates including today. A request may cover up to 31 days. Optional `asset_id` and `floor_plan_id` filters take ULIDs. For JSON, pass the returned `next_page` as `page` and use `per_page` to choose one to 500 rows. The API limits requests to 30 per minute.

The response includes floor-plan X, Y and Z in meters, pre-filter X/Y when recorded, latitude and longitude in decimal degrees when stored, confidence, estimated error in meters, the calculation method and UTC timestamps. Floor-plan coordinates are relative to the identified floor. LoraTrack does not derive GPS coordinates from an indoor point. Missing measurements are JSON nulls or empty CSV cells. CSV text that spreadsheet software could interpret as a formula is prefixed with an apostrophe. Latitude and longitude are separate numeric columns.

## TTI Ingestion

```text
POST /api/v1/ingest/tti/{connector}
```

Headers:

```text
Authorization: Bearer {webhook_token}
Content-Type: application/json
Accept: application/json
```

Minimum payload:

```json
{
  "end_device_ids": {
    "device_id": "tracker-01",
    "dev_eui": "0011223344556677"
  },
  "uplink_message": {
    "f_port": 1,
    "f_cnt": 42,
    "received_at": "2026-07-10T11:24:49Z",
    "decoded_payload": {
      "beacons": [
        {"mac": "AA:BB:CC:DD:EE:01", "rssi": -76},
        {"mac": "AA:BB:CC:DD:EE:02", "rssi": -78},
        {"mac": "AA:BB:CC:DD:EE:03", "rssi": -80}
      ]
    }
  }
}
```

Accepted response:

```json
{
  "accepted": true,
  "duplicate": false,
  "event_id": "01...",
  "request_id": "..."
}
```

Status codes:

- `202`: accepted.
- `401`: invalid token.
- `404`: connector not found, inactive, or wrong provider.
- `413`: payload larger than 1 MB.
- `422`: validation failure.
- `429`: throttled.

## Meraki Ingestion

Receiver validation:

```text
GET /api/v1/ingest/meraki/{connector}
```

Reception:

```text
POST /api/v1/ingest/meraki/{connector}
```

The connector must be active and configured. Internal normalization produces `telemetry_events`, `signal_observations`, access point devices, and positions when mapping is sufficient.

Authenticated Meraki POST requests are stored in a durable, idempotent inbox and receive `200 OK` before normalization. The shared secret is removed before persistence. `schedule:run` processes pending inbox records, normalizes and deduplicates observations, creates telemetry events, records connector activity, and dispatches downstream observation processing.

Rejected Meraki POST requests are recorded separately from accepted telemetry. LoraTrack retains only the 10 most recent rejections per connector with the HTTP status, sanitized reason, declared version/type, request ID, and a keyed hash of the source IP. Shared secrets and complete request payloads are never stored in this diagnostic history. These records do not increment the failed telemetry counter because no `telemetry_event` was accepted.

The connector detail counters link to filtered accepted telemetry (`received`, `processed`, `pending`, or `failed`) or to the separate rejected-request history.

## Map Data

```text
GET /map/{floorPlan}/data
```

Authorization:

- authenticated session;
- `maps.view` permission.

Conceptual response:

```json
{
  "anchors": [
    {
      "id": "01...",
      "name": "Beacon A",
      "identifier": "AABBCCDDEE01",
      "type": "beacon",
      "x": 0.1,
      "y": 0.2
    }
  ],
  "positions": [
    {
      "asset_id": "01...",
      "name": "Pump 01",
      "x": 0.5,
      "y": 0.4,
      "x_meters": 5.0,
      "y_meters": 4.0,
      "confidence": 0.91,
      "accuracy_meters": 1.2,
      "calculated_at": "2026-07-10T11:24:50Z",
      "evidence": []
    }
  ]
}
```

## Asset Track

View:

```text
GET /assets/{asset}/track
```

Data:

```text
GET /assets/{asset}/track/data?floor_plan_id={id}&range=24h
```

Parameters:

- `floor_plan_id`: optional.
- `range`: `1h`, `24h`, `7d`, `30d`.
- `from`: optional date.
- `to`: optional date.
- `after`: optional incremental update date.

The response contains asset metadata, floor plan metadata, and historical `position_estimates`.

## Connector Administration

Admin web routes:

- `GET /connectors`
- `GET /connectors/{connector}`
- `GET /connectors/create/{provider}`
- `POST /connectors`
- `POST /connectors/{connector}/test`
- `POST /connectors/{connector}/toggle`
- `POST /connectors/{connector}/rotate-webhook-token`
- `POST /connectors/{connector}/sync`
- `POST /connectors/{connector}/csv`

Secrets must not be returned in full to the browser after storage.

## Floor Plans, Zones, and Installations

Relevant routes:

- `GET /floor-plans`
- `GET /floor-plans/{floorPlan}/file`
- `GET /floor-plans/{floorPlan}/model`
- `POST /floor-plans`
- `PUT /floor-plans/{floorPlan}`
- `POST /floor-plans/{floorPlan}/zones`
- `POST /floor-plans/{floorPlan}/installations`
- `PUT /installations/{deviceInstallation}`

Mutation permission:

```text
plans.manage
```

## Assets

Relevant routes:

- `GET /assets`
- `GET /assets/{asset}/photo`
- `POST /assets`
- `PUT /assets/{asset}`
- `POST /assets/{asset}/assignments`
- `DELETE /asset-assignments/{assignment}`
- `POST /assets/{asset}/refresh-position`

Mutation permission:

```text
assets.manage
```

## Error Observability

For investigations, correlate:

- `X-Request-ID` when present;
- `telemetry_events.id`;
- `connectors.id`;
- `jobs.uuid` when applicable;
- `observed_at`, `received_at`, and `processed_at`;
- Laravel logs.

## Future OpenAPI Requirements

- Versioned schemas per endpoint.
- Stable error code catalog.
- Pagination and filter documentation.
- Permission documentation per route.
- Sanitized examples per provider.
- Outbound webhook contracts if added.
