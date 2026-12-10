/*
 * The map on the region editor: draw, reshape and delete the region's shapes,
 * and show where corner addresses and test addresses landed.
 *
 * The page's Livewire component owns the data. This keeps the map and the
 * component's `geometry` property (a GeoJSON MultiPolygon string) in step:
 * drawing writes to it, and the server replaces it after an address lookup by
 * dispatching `region-geometry-replaced`.
 *
 * Registered straight away when Livewire has already put Alpine on window (its
 * script tag runs before this deferred module), and again on alpine:init in case
 * it has not. Livewire starts Alpine on DOMContentLoaded, after modules run.
 */
import L from 'leaflet';
import '@geoman-io/leaflet-geoman-free';
import 'leaflet/dist/leaflet.css';
import '@geoman-io/leaflet-geoman-free/dist/leaflet-geoman.css';

// Shape and pin colours, matched to the app's primary/success/danger tokens at
// runtime so they follow light and dark mode.
function token(name, fallback) {
    const value = getComputedStyle(document.documentElement).getPropertyValue(name).trim();
    return value || fallback;
}

function regionMap({ geometry, country, tiles, editable }) {
    return {
        map: null,
        shapes: null,
        pins: null,

        init() {
            const primary = token('--color-primary', '#2563eb');

            this.map = L.map(this.$refs.map, { scrollWheelZoom: true });

            L.tileLayer(tiles.url, {
                attribution: tiles.attribution,
                maxZoom: tiles.maxZoom,
            }).addTo(this.map);

            this.shapes = L.featureGroup().addTo(this.map);
            this.pins = L.layerGroup().addTo(this.map);

            this.map.pm.setPathOptions({ color: primary, fillColor: primary, fillOpacity: 0.15, weight: 2 });
            this.map.pm.setGlobalOptions({ layerGroup: this.shapes, snappable: true, allowSelfIntersection: false });

            if (editable) {
                this.map.pm.addControls({
                    position: 'topleft',
                    drawMarker: false,
                    drawCircleMarker: false,
                    drawPolyline: false,
                    drawCircle: false,
                    drawText: false,
                    drawPolygon: true,
                    drawRectangle: true,
                    editMode: true,
                    dragMode: true,
                    cutPolygon: true,
                    removalMode: true,
                    rotateMode: false,
                });

                this.map.on('pm:create', ({ layer }) => {
                    this.watch(layer);
                    this.sync();
                });
                this.map.on('pm:remove', () => this.sync());
                // Cutting a hole replaces the layer with a new one.
                this.map.on('pm:cut', ({ layer }) => {
                    this.watch(layer);
                    this.sync();
                });
            }

            this.load(geometry, { fit: true, country });
        },

        // Re-serialise after any vertex drag or move of an existing shape.
        watch(layer) {
            layer.on('pm:edit pm:dragend pm:rotateend', () => this.sync());
        },

        load(geometry, { fit = false, country = 'US' } = {}) {
            this.shapes.clearLayers();

            const parsed = typeof geometry === 'string' && geometry !== '' ? JSON.parse(geometry) : geometry;

            if (parsed && parsed.coordinates && parsed.coordinates.length) {
                L.geoJSON(parsed, {
                    style: () => this.map.pm.getGlobalOptions().pathOptions ?? {},
                }).eachLayer((layer) => {
                    this.shapes.addLayer(layer);
                    this.watch(layer);
                });
            }

            if (fit) {
                this.fit(country);
            }
        },

        fit(country = 'US') {
            const bounds = this.shapes.getBounds();

            if (bounds.isValid()) {
                this.map.fitBounds(bounds, { padding: [24, 24] });
            } else if (country === 'CA') {
                this.map.setView([56.1, -106.3], 4);
            } else {
                this.map.setView([39.8, -98.6], 4);
            }
        },

        // Every polygon on the map, as one MultiPolygon, written to the component.
        // Deferred: nothing is sent to the server until the next action (save, test).
        sync() {
            const coordinates = [];

            this.shapes.eachLayer((layer) => {
                if (!(layer instanceof L.Polygon)) {
                    return;
                }

                const shape = layer.toGeoJSON().geometry;

                if (shape.type === 'Polygon') {
                    coordinates.push(shape.coordinates);
                } else if (shape.type === 'MultiPolygon') {
                    coordinates.push(...shape.coordinates);
                }
            });

            this.$wire.geometry = coordinates.length
                ? JSON.stringify({ type: 'MultiPolygon', coordinates })
                : '';
        },

        // After the server looked up corner addresses and built the shape.
        replaced({ geometry, corners }) {
            this.load(geometry);
            this.pins.clearLayers();

            (corners || []).forEach((corner, index) => {
                if (!corner.ok) {
                    return;
                }

                L.circleMarker([corner.lat, corner.lng], {
                    radius: 7,
                    color: token('--color-surface-fg', '#111827'),
                    fillColor: token('--color-surface', '#ffffff'),
                    fillOpacity: 1,
                    weight: 2,
                })
                    .bindTooltip(`${index + 1}. ${corner.formatted_address || corner.address}`)
                    .addTo(this.pins);
            });

            this.fit();
        },

        // After the test box ran an address.
        tested({ lat, lng, inside, label }) {
            const color = inside ? token('--color-success', '#16a34a') : token('--color-danger', '#dc2626');

            L.circleMarker([lat, lng], { radius: 9, color, fillColor: color, fillOpacity: 0.8, weight: 2 })
                .bindTooltip(label)
                .addTo(this.pins)
                .openTooltip();

            this.map.panTo([lat, lng]);
        },

        destroy() {
            this.map?.remove();
        },
    };
}

function register() {
    window.Alpine.data('regionMap', regionMap);
}

if (window.Alpine) {
    register();
}

document.addEventListener('alpine:init', register);
