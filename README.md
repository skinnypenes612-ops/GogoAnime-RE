# Going Merry — AnimeParadise Backend

This repository contains the PHP backend used by **Going Merry**, a native Samsung Tizen anime app. The current integration exposes AnimeParadise through a small JSON API so the TV app does not need to implement the provider's API itself.

> **Current scope:** Anime only, using AnimeParadise as the primary source. Movies, TV shows, and cartoons are deliberately out of scope until the anime catalogue and playback path work end-to-end.

## Deployment

- **Platform:** Railway
- **Service URL:** https://gogoanime-re-production.up.railway.app
- **AnimeParadise bridge:** `/api/v1/animeparadise.php`
- **Provider API:** `https://api.animeparadise.moe`
- **Provider stream endpoint:** `https://stream.animeparadise.moe`
- **Deployment branch:** `railway-deploy-going-merry`

The deployed API base URL is:

```
https://gogoanime-re-production.up.railway.app/api/v1/animeparadise.php
```

## Architecture

```text
Samsung Tizen app
       |
       | HTTPS JSON requests
       v
Railway PHP backend
       |
       | Provider API requests
       v
AnimeParadise API / stream service
       |
       | HLS manifest and subtitle references
       v
Tizen AVPlay (native playback)
```

The backend adapts provider responses into a consistent JSON shape for the app. The intended playback path is native Tizen AVPlay. The bridge inspects the HLS master playlist and reports variants; it does not currently transcode video or guarantee that every upstream stream is compatible with the TV.

## API

All operations use HTTP GET and return JSON. CORS is currently enabled for all origins. An OPTIONS preflight request is also supported.

### 1. Catalogue and search

```http
GET /api/v1/animeparadise.php?action=catalog&page=1
GET /api/v1/animeparadise.php?action=catalog&page=1&q=Frieren
GET /api/v1/animeparadise.php?action=catalog&page=1&sort=POPULARITY
```

Parameters:

| Parameter | Required | Description |
|---|---:|---|
| `action` | No | `catalog` (default) |
| `page` | No | Page number; minimum 1 |
| `q` | No | Search text |
| `sort` | No | `POPULARITY`, `RELEASE_DATE`, or `POST_DATE`; defaults to `POPULARITY` |

Successful responses include `ok`, `source`, `page`, `query`, `sort`, `pagination`, and a `data` array. Anime cards currently normalize provider ID, slug, title, original title, synopsis, poster/cover, type, status, year, season, genres, episode count, rating, and available-language information.

### 2. Recently added anime

```http
GET /api/v1/animeparadise.php?action=recent&page=1
```

Returns deduplicated anime cards based on recently added episodes. Cards may also include `latest_episode`, `latest_episode_uid`, and `latest_episode_image`.

### 3. Anime details

```http
GET /api/v1/animeparadise.php?action=anime&slug=sousou-no-frieren
```

Requires `slug`. Returns the normalized anime card in the `anime` property.

### 4. Episode list

```http
GET /api/v1/animeparadise.php?action=episodes&anime_id=PROVIDER_ANIME_ID
```

Requires `anime_id`, which is the provider's internal anime ID (not the slug). Returns `anime_id`, `count`, and a `data` array. Each episode includes its UID, number, title, image, air date, and a `has_stream` indicator.

### 5. Episode stream and playback metadata

```http
GET /api/v1/animeparadise.php?action=episode&anime_id=PROVIDER_ANIME_ID&uid=EPISODE_UID
```

Requires both `anime_id` and episode `uid`. The bridge resolves the provider episode, obtains its HLS playlist, and returns:

- Episode identity and available `skip_data` (intro/outro metadata, if supplied upstream).
- HLS master-playlist URL and HTTP status.
- Available variant URLs, heights, bandwidths, and labels when they can be parsed from the playlist.
- A descending `available_heights` list for quality selection.
- Subtitle track references returned by the provider, with labels and types.

The endpoint returns HTTP 200 when an HLS manifest is successfully retrieved and recognized; otherwise it returns an error response (normally HTTP 502). A successful response means the manifest was found, **not** that the TV has successfully played it.

## Response and error conventions

- Successful operations return `ok: true` and identify `source: "animeparadise"`.
- Invalid or missing request parameters return HTTP 400.
- Unsupported HTTP methods return HTTP 405.
- Upstream/provider failures and missing or unavailable HLS manifests return HTTP 502.
- Unknown actions return HTTP 400 and include the supported action names.
- Responses are JSON encoded as UTF-8.

## Playback compatibility

The app is intended to use **Samsung Tizen AVPlay**, not a browser-based video player or a Jellyfin client.

Important implementation rules:

1. Treat provider stream URLs as candidates, not proof of playback compatibility.
2. Use only quality variants actually reported by the HLS manifest.
3. Display only subtitle tracks actually returned by the provider.
4. Test the stream, video codec/profile, audio codec, and manifest behavior on the target Samsung TV.
5. Do not claim playback is working until it has been tested on the TV.

The bridge currently discovers HLS variants; it does not perform codec conversion, audio transcoding, or subtitle conversion.

## Current status

| Component | Status |
|---|---|
| Railway service deployment | Deployed |
| AnimeParadise PHP bridge | Implemented |
| Catalogue, recent, details, episodes, and episode resolution actions | Implemented in the bridge |
| Live provider reliability | Requires continued monitoring |
| Native Tizen app integration | In progress |
| AVPlay playback on the target TV | Not yet verified end-to-end |
| Movies, TV shows, and cartoons | Not started; intentionally deferred |

Work proceeds one stage at a time: complete and verify the anime path before adding other content categories.

## Development notes

- Keep provider-specific request handling inside the backend adapter.
- Keep the Tizen app dependent on the normalized backend response rather than AnimeParadise's raw API schema.
- Preserve the distinction between the provider anime ID, anime slug, and episode UID.
- Do not add AniList as a metadata dependency.
- Do not introduce an Android helper or browser-only playback path unless a demonstrated Tizen limitation makes it necessary.
- Do not store credentials or secrets in this README or commit them to the repository.

## Repository context

The repository originated as a GogoAnime-based PHP web application. The Going Merry deployment branch uses the AnimeParadise bridge described above for the native Tizen app. Legacy website/CMS files may remain in the repository; they are not the documented playback architecture for Going Merry.

## License

Refer to the repository's `LICENSE` file for the applicable license terms.
