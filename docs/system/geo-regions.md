# Map Regions

Named areas on a map that Intelligent Series scripts can ask about: *is this caller's
address inside the north dispatch zone?* Regions are drawn here, and scripts check
addresses against them with the [Region Contains API](../api/regions/contains.md).

Regions belong to the whole installation, not to a team, like the
[WCTP Gateway](wctp-gateway.md). A script can check one region by its script name, or a
client's whole service area: tag regions with Intelligent Series client numbers, and a
check by client number asks *is this address inside any of this client's regions?* Tags do
not limit which scripts may use a region; any script with a token can still check it by
name.

## Setup

1. **Turn the feature on.** System → General → System Features → **Map Regions**. While it
   is off, the pages and the API both answer 404.
2. **Add a Geocodio key.** System → [Integrations](integrations.md#geocodio) → Geocodio. Once
   a region exists, its **Test address** action confirms the key works.
3. **Make sure the API Gateway is on**, since the region API is one of its endpoints.
   See [API Gateway](api-gateway.md).
4. **Give people access.** The Administrator and Technical roles have both capabilities by
   default. Others can be granted them in [Permissions](permissions.md):

   | Capability | Grants |
   |------------|--------|
   | `regions.view` | See the region list and test addresses against regions |
   | `regions.manage` | Create, edit, activate/deactivate and delete regions (includes `regions.view`) |

   Someone who holds these without `system.access` gets a **Map Regions** link in the top
   navigation.
5. **Create a token for scripts.** On the API Tokens page, create a token with the
   **`regions:check`** permission ticked. Scripts cannot use the API without it.

## Creating a region

System → Map Regions → **New Region**.

| Field | Notes |
|-------|-------|
| **Name** | For people |
| **Script name** | What scripts put in the URL: lowercase letters, numbers and dashes, e.g. `north-dispatch-zone`. It is filled in from the name until you edit it. Renaming it breaks scripts that use the old name |
| **Client numbers** | Optional. Makes the region part of each client's service area for [checks by client](../api/regions/contains.md#by-client-number), and lets you find it in the list |
| **Country** | United States or Canada: where addresses are looked up |
| **Minimum match** | The least precise address match accepted (see below) |
| **Active** | Scripts asking about an inactive region get a 404 |

### The boundary

Two ways to define it:

- **Draw on map.** Use the tools on the left of the map: draw a polygon or rectangle,
  drag points to reshape it, move it, cut out holes, or delete a shape. A region can have
  several separate shapes.
- **From addresses.** List at least three addresses, one per line, **in order around the
  edge**, and press **Look up addresses**. Each address is one Geocodio lookup. Any that
  cannot be found are marked, and nothing changes until all of them are. The shape they
  outline replaces whatever is drawn, and you can still adjust it on the map afterwards.

A boundary whose edges cross (usually corner addresses listed out of order, which draws a
bow tie) is refused with a message naming the edges. Regions are limited to 2,000 points.

### Minimum match

Geocodio says how precisely it located each address:

| Precision | Meaning |
|-----------|---------|
| **Rooftop** | The building itself |
| **Address** | Estimated along the street from the house number; usually within tens of metres |
| **Street** | Only the street or an intersection |

Matches below the region's minimum get a 422, so the script can ask the caller to confirm
the address. **Address** suits most regions. Choose **Rooftop** when a boundary runs
between neighbouring buildings and an estimate is not good enough; note that fewer
addresses match at rooftop precision, especially in rural areas.

A match that only reaches a city, postal code, county or state is always a 422, whatever
the minimum. A point in the middle of a town cannot say which side of a boundary an address
is on.

### Testing

The editor has a **Test an address** box that checks against the boundary as it is on
screen, saved or not, and drops a pin on the map. The region list has the same **Test
address** action for saved regions, which is also available to `regions.view` holders.
Both run exactly what the API runs and show the status a script would get.

## Deleting

Deleting a region makes scripts that use it get 404. Its script name becomes free for a new
region straight away.

## Map tiles

The map's background comes from OpenStreetMap's public tile server by default, which is
fine for a few people editing regions. To use another provider (MapTiler, Stadia, your own
tile server), set these in `.env`:

```dotenv
MAP_TILE_URL=https://tiles.example.com/{z}/{x}/{y}.png
MAP_TILE_ATTRIBUTION="&copy; Example Maps"
MAP_TILE_MAX_ZOOM=19
```

Tiles are only used to draw the editor's map. They play no part in answering the API.

## How the answer is worked out

1. The address is looked up with Geocodio in the region's country. Successful lookups are
   cached for 90 days, keyed by a hash of the address, so repeat addresses cost nothing.
2. The match's precision is checked against the region's minimum.
3. The point is tested against the boundary in Mission Control itself. The boundary never
   leaves your server.

Limits worth knowing:

- Distances treat the map as flat. Across a service area that is accurate to well under a
  metre, far better than any address lookup.
- Regions that cross the 180° meridian (only the far western Aleutian Islands) are not
  supported.
- A point exactly on a boundary counts as inside.

### Checking by client number

The address is looked up once per country among the client's active regions (not once per
region) and tested against each of them:

- Inside **any** region: the answer is inside, even if another of the client's regions
  refused the match as less precise than its minimum.
- Outside every region that accepted the match, while another region refused it: 422. The
  address might be in the region that refused it, so the script should confirm it.
- Outside every region, all of which accepted the match: outside.
