/**
 * AEDFinder portal map renderer.
 *
 * Reads the JSON payload that View::mapBox() embeds in each `.map`
 * element and draws it with Leaflet. Tile URL, attribution and zoom all
 * come from SYSTEM_CONFIG (MAP group), so switching tile providers is a
 * settings change, not a code change.
 *
 * Labels are plain text passed through Leaflet's own tooltip renderer:
 * an AED name is data, never markup, so nothing an admin types can become
 * HTML. Circle markers need no image assets and scale cleanly.
 */
(function () {
    'use strict';

    if (typeof window.L === 'undefined') {
        return;
    }

    document.querySelectorAll('.map[data-map]').forEach(function (element) {
        var payload;

        try {
            payload = JSON.parse(element.getAttribute('data-map'));
        } catch (error) {
            return;
        }

        var map = window.L.map(element, {
            scrollWheelZoom: false   // page scroll must win over map zoom
        });

        var layer = window.L.tileLayer(payload.tiles.url, {
            attribution: payload.tiles.attribution,
            maxZoom: 19
        }).addTo(map);

        // A tile provider can refuse the request (rate limit, usage policy,
        // no connectivity). Say so instead of leaving a grid of broken
        // images: the markers are still positioned correctly on a blank
        // canvas and that is the information a responder needs.
        var warned = false;

        layer.on('tileerror', function () {
            if (warned) {
                return;
            }

            warned = true;

            var notice = document.createElement('div');
            notice.className = 'map-notice';
            notice.textContent = 'Map tiles are unavailable — markers still show positions.';
            element.appendChild(notice);
        });

        var points = payload.points || [];

        // Campus AEDs sit within a few hundred metres of each other, so
        // every label anchored "top" lands on its neighbour. Rotating the
        // anchor keeps neighbouring labels apart without a clustering
        // plugin.
        var anchors = [
            { direction: 'top', offset: [0, -8] },
            { direction: 'right', offset: [10, 0] },
            { direction: 'bottom', offset: [0, 8] },
            { direction: 'left', offset: [-10, 0] }
        ];

        points.forEach(function (point, index) {
            var sos = point.kind === 'sos';
            var anchor = anchors[index % anchors.length];

            var marker = window.L.circleMarker([point.lat, point.lng], {
                radius: sos ? 9 : 7,
                weight: 2,
                color: sos ? '#B91C1C' : '#047857',
                fillColor: sos ? '#DC2626' : '#10B981',
                fillOpacity: 0.95
            }).addTo(map);

            var text = (sos ? 'SOS ' : 'AED ') + point.label
                + (point.sub ? ' · ' + point.sub : '');

            marker.bindTooltip(text, {
                permanent: true,
                direction: anchor.direction,
                offset: anchor.offset,
                className: 'map-tooltip' + (sos ? ' map-tooltip--sos' : '')
            });
        });

        // Fit to the open alerts when there are any: they are what a
        // responder is reacting to. Fitting every point pulled the view out
        // to a gate 8 km away and stacked the campus labels on each other.
        var focus = points.filter(function (point) {
            return point.kind === 'sos';
        });

        var fit = (focus.length > 0 ? focus : points).map(function (point) {
            return [point.lat, point.lng];
        });

        if (fit.length === 1) {
            map.setView(fit[0], payload.zoom);
        } else if (fit.length > 1) {
            map.fitBounds(fit, { padding: [70, 70], maxZoom: payload.zoom });
        } else {
            map.setView(payload.center, payload.zoom);
        }
    });
}());
