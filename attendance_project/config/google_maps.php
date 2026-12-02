
<?php
// GPS diagnostics are optional.
$teacherGpsDiagnosticsEnabled = defined('GPS_DIAGNOSTICS_ENABLED')
    ? (bool) constant('GPS_DIAGNOSTICS_ENABLED')
    : false;
?>
```

Keep the `<script>` tag immediately after that PHP block.

## 3. Replace the Google Maps JavaScript

Inside the same `dashboard.php`, find this line:

```javascript
const googleMapsApiKey = <?= json_encode(GOOGLE_MAPS_API_KEY, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
```

Start selecting from that line and continue through the entire existing `createCheckinLocationMap()` function, ending immediately after:

```javascript
return mapFrame;
}
```

Replace that entire section with the following Leaflet implementation.

<CodeBlock language="javascript" editable>
const gpsDiagnosticsEnabled = <?= json_encode($teacherGpsDiagnosticsEnabled) ?>;

const reviewList = document.getElementById('teacher-checkin-review-list');
const reviewCount = document.getElementById('teacher-checkin-review-count');
const gpsReviewSidebarLink = document.getElementById('teacher-gps-review-sidebar-link');
const gpsReviewSidebarBadge = document.getElementById('teacher-gps-review-sidebar-badge');

let reviewActionBusy = false;
let lastRenderedCheckinSnapshot = null;

// Load Leaflet only once, even when multiple inspection maps are displayed.
let leafletLoadPromise = null;

function loadLeaflet() {
    if (window.L) {
        return Promise.resolve(window.L);
    }

    if (leafletLoadPromise) {
        return leafletLoadPromise;
    }

    const loadingTask = new Promise((resolve, reject) => {
        const css = document.createElement('link');

        css.rel = 'stylesheet';
        css.href = 'https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/leaflet.css';
        css.integrity = 'sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=';
        css.crossOrigin = 'anonymous';

        css.onload = () => {
            const script = document.createElement('script');

            script.src = 'https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/leaflet.js';
            script.integrity = 'sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=';
            script.crossOrigin = 'anonymous';

            script.onload = () => {
                if (window.L) {
                    resolve(window.L);
                } else {
                    reject(new Error('Leaflet loaded, but its JavaScript library was not initialized.'));
                }
            };

            script.onerror = () => {
                reject(new Error('Leaflet JavaScript could not be downloaded. Check your internet connection.'));
            };

            document.head.appendChild(script);
        };

        css.onerror = () => {
            reject(new Error('Leaflet map styles could not be loaded. Check your internet connection.'));
        };

        document.head.appendChild(css);
    });

    leafletLoadPromise = loadingTask.catch((error) => {
        leafletLoadPromise = null;
        throw error;
    });

    return leafletLoadPromise;
}


// Create a safe popup using text nodes rather than inserting server data as HTML.
function createMapPopup(title, details) {
    const content = document.createElement('div');
    content.className = 'campuspulse-map-info';

    const heading = document.createElement('strong');
    heading.textContent = title;

    content.appendChild(heading);

    for (const detail of details) {
        const line = document.createElement('div');
        line.textContent = detail;
        content.appendChild(line);
    }

    return content;
}


function createCheckinLocationMap(request, campusRadiusM, campusLocation) {
    const latitude = Number(request.latitude);
    const longitude = Number(request.longitude);

    if (
        request.latitude === null ||
        request.longitude === null ||
        !Number.isFinite(latitude) ||
        latitude < -90 ||
        latitude > 90 ||
        !Number.isFinite(longitude) ||
        longitude < -180 ||
        longitude > 180
    ) {
        return null;
    }

    const campusLatitude = Number(campusLocation?.latitude);
    const campusLongitude = Number(campusLocation?.longitude);

    const hasCampusLocation =
        Number.isFinite(campusLatitude) &&
        campusLatitude >= -90 &&
        campusLatitude <= 90 &&
        Number.isFinite(campusLongitude) &&
        campusLongitude >= -180 &&
        campusLongitude <= 180;

    const radiusM = Number(campusRadiusM);

    const hasGeofence =
        hasCampusLocation &&
        Number.isFinite(radiusM) &&
        radiusM > 0;

    const studentPosition = [latitude, longitude];

    const campusPosition = hasCampusLocation
        ? [campusLatitude, campusLongitude]
        : null;

    const mapFrame = document.createElement('div');
    mapFrame.className = 'teacher-checkin-map-frame';

    const mapHost = document.createElement('div');
    mapHost.className = 'teacher-checkin-leaflet-map';

    // Leaflet requires a container with a defined height.
    mapHost.style.width = '100%';
    mapHost.style.height = '360px';
    mapHost.style.minHeight = '280px';
    mapHost.style.borderRadius = '10px';
    mapHost.style.background = '#f1f3f5';

    mapHost.setAttribute(
        'aria-label',
        'Map showing campus and student GPS locations'
    );

    const mapStatus = document.createElement('div');
    mapStatus.className = 'small text-warning mt-2';
    mapStatus.setAttribute('role', 'status');
    mapStatus.hidden = true;

    mapFrame.append(mapHost, mapStatus);

    let map = null;
    let mapBounds = null;
    let mapPromise = null;

    function showMapMessage(message, warning = true) {
        mapStatus.textContent = message;
        mapStatus.className = warning
            ? 'small text-warning mt-2'
            : 'small text-secondary mt-2';
        mapStatus.hidden = false;
    }

    mapFrame.loadMap = () => {
        if (map) {
            map.invalidateSize();
            return Promise.resolve(map);
        }

        if (mapPromise) {
            return mapPromise;
        }

        mapHost.hidden = false;
        mapStatus.hidden = true;

        mapPromise = loadLeaflet()
            .then((L) => {
                // Road map tiles with visible OpenStreetMap attribution.
                map = L.map(mapHost, {
                    zoomControl: true,
                    scrollWheelZoom: false,
                    attributionControl: true
                });

                const tileLayer = L.tileLayer(
                    'https://tile.openstreetmap.org/{z}/{x}/{y}.png',
                    {
                        maxZoom: 19,
                        attribution:
                            '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener noreferrer">OpenStreetMap</a> contributors'
                    }
                ).addTo(map);

                let tileErrorShown = false;

                tileLayer.on('tileerror', () => {
                    if (tileErrorShown) return;

                    tileErrorShown = true;

                    showMapMessage(
                        'Some map tiles could not be loaded. Check your internet connection or try again.'
                    );
                });

                mapBounds = L.latLngBounds([studentPosition]);

                // Student location: red marker.
                const studentMarker = L.circleMarker(
                    studentPosition,
                    {
                        radius: 10,
                        color: '#ffffff',
                        weight: 3,
                        fillColor: '#d93025',
                        fillOpacity: 1
                    }
                ).addTo(map);

                const studentAccuracy =
                    request.accuracy_m !== null &&
                    request.accuracy_m !== undefined
                        ? Number(request.accuracy_m)
                        : NaN;

                const studentDetails = [
                    'Latitude: ' + latitude.toFixed(7),
                    'Longitude: ' + longitude.toFixed(7),
                    'GPS accuracy: ' +
                        (
                            Number.isFinite(studentAccuracy)
                                ? '±' + Math.round(studentAccuracy) + ' m'
                                : 'Unavailable'
                        ),
                    'Recorded: ' +
                        (
                            request.location_recorded_at ||
                            request.created_at ||
                            'Time unavailable'
                        )
                ];

                studentMarker.bindPopup(
                    createMapPopup('Student Location', studentDetails)
                );

                // Campus location: green marker and geofence circle.
                let campusCircle = null;

                if (hasCampusLocation) {
                    const campusMarker = L.circleMarker(
                        campusPosition,
                        {
                            radius: 10,
                            color: '#ffffff',
                            weight: 3,
                            fillColor: '#188038',
                            fillOpacity: 1
                        }
                    ).addTo(map);

                    campusMarker.bindPopup(
                        createMapPopup('Campus Location', [
                            'Latitude: ' + campusLatitude.toFixed(7),
                            'Longitude: ' + campusLongitude.toFixed(7),
                            'Geofence radius: ' +
                                (
                                    hasGeofence
                                        ? Math.round(radiusM) + ' m'
                                        : 'Not configured'
                                )
                        ])
                    );

                    mapBounds.extend(campusPosition);

                    if (hasGeofence) {
                        campusCircle = L.circle(
                            campusPosition,
                            {
                                radius: radiusM,
                                color: '#188038',
                                weight: 2,
                                opacity: 0.9,
                                fillColor: '#34a853',
                                fillOpacity: 0.16
                            }
                        ).addTo(map);

                        mapBounds.extend(campusCircle.getBounds());
                    }
                } else {
                    showMapMessage(
                        'Campus coordinates are not configured. You can still view the saved student location.'
                    );
                }

                // Distance from campus.
                if (
                    request.campus_distance_m !== null &&
                    request.campus_distance_m !== undefined
                ) {
                    const distance = document.createElement('div');

                    distance.className = 'campuspulse-map-distance';
                    distance.textContent =
                        'Distance from campus: ' +
                        Math.round(Number(request.campus_distance_m)) +
                        ' m';

                    const distanceControl = L.control({
                        position: 'bottomleft'
                    });

                    distanceControl.onAdd = () => distance;

                    distanceControl.addTo(map);
                }

                // Legend.
                const legendControl = L.control({
                    position: 'bottomright'
                });

                legendControl.onAdd = () => {
                    const legend = L.DomUtil.create(
                        'div',
                        'campuspulse-map-legend'
                    );

                    legend.style.background = '#ffffff';
                    legend.style.padding = '8px 10px';
                    legend.style.borderRadius = '8px';
                    legend.style.boxShadow =
                        '0 1px 5px rgba(0,0,0,0.25)';
                    legend.style.fontSize = '12px';

                    const entries = [
                        ['#188038', 'Campus Location'],
                        ['#d93025', 'Student Location']
                    ];

                    for (const [color, label] of entries) {
                        const row = document.createElement('div');

                        row.style.display = 'flex';
                        row.style.alignItems = 'center';
                        row.style.gap = '7px';

                        const marker = document.createElement('span');

                        marker.style.width = '10px';
                        marker.style.height = '10px';
                        marker.style.display = 'inline-block';
                        marker.style.borderRadius = '50%';
                        marker.style.backgroundColor = color;

                        const text = document.createElement('span');
                        text.textContent = label;

                        row.append(marker, text);
                        legend.appendChild(row);
                    }

                    return legend;
                };

                legendControl.addTo(map);

                // Map controls.
                const actionsControl = L.control({
                    position: 'topleft'
                });

                actionsControl.onAdd = () => {
                    const panel = L.DomUtil.create(
                        'div',
                        'campuspulse-map-actions'
                    );

                    panel.style.display = 'flex';
                    panel.style.flexWrap = 'wrap';
                    panel.style.gap = '5px';
                    panel.style.padding = '5px';
                    panel.style.background = '#ffffff';
                    panel.style.borderRadius = '6px';
                    panel.style.boxShadow =
                        '0 1px 5px rgba(0,0,0,0.25)';

                    function addAction(label, callback) {
                        const button = document.createElement('button');

                        button.type = 'button';
                        button.className = 'btn btn-light btn-sm';
                        button.textContent = label;

                        button.addEventListener('click', (event) => {
                            event.preventDefault();
                            callback();
                        });

                        panel.appendChild(button);
                    }

                    addAction('Reset View', () => {
                        if (mapBounds?.isValid()) {
                            map.fitBounds(mapBounds, {
                                padding: [25, 25],
                                maxZoom: 17
                            });
                        }
                    });

                    if (hasCampusLocation) {
                        addAction('Center on Campus', () => {
                            map.setView(campusPosition, 17);
                        });
                    }

                    addAction('Center on Student', () => {
                        map.setView(studentPosition, 17);
                    });

                    L.DomEvent.disableClickPropagation(panel);
                    L.DomEvent.disableScrollPropagation(panel);

                    return panel;
                };

                actionsControl.addTo(map);

                // Initial map view.
                if (hasCampusLocation && mapBounds.isValid()) {
                    map.fitBounds(mapBounds, {
                        padding: [30, 30],
                        maxZoom: 17
                    });
                } else {
                    map.setView(studentPosition, 16);
                }

                // Ensure Leaflet calculates the correct size after becoming visible.
                window.requestAnimationFrame(() => {
                    if (!map) return;

                    map.invalidateSize();

                    if (mapBounds?.isValid()) {
                        map.fitBounds(mapBounds, {
                            padding: [30, 30],
                            maxZoom: 17
                        });
                    }
                });

                return map;
            })
            .catch((error) => {
                mapPromise = null;

                mapHost.hidden = true;

                showMapMessage(
                    error.message ||
                    'Leaflet could not be loaded. Check your internet connection.'
                );

                console.error('[CampusPulse] Leaflet map error:', error);
            });

        return mapPromise;
    };

    mapFrame.invalidateMapSize = () => {
        if (!map) return;

        window.requestAnimationFrame(() => {
            if (!map) return;

            map.invalidateSize();

            if (mapBounds?.isValid()) {
                map.fitBounds(mapBounds, {
                    padding: [30, 30],
                    maxZoom: 17
                });
            }
        });
    };

    mapFrame.destroyMap = () => {
        if (map) {
            map.remove();
            map = null;
        }

        mapBounds = null;
        mapPromise = null;
    };

    return mapFrame;
}
