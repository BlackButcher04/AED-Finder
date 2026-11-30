<?php
/**
 * Map container. Rendered by View::mapBox(); the payload is read by
 * public/assets/portal-map.js.
 *
 * The <noscript> list is not decoration: without JavaScript the map cannot
 * draw, so the coordinates of every point are still stated in text.
 *
 * @var string $id
 * @var string $json
 * @var array<string, mixed> $payload
 */

use AEDFinder\Portal\View;

$points = $payload['points'] ?? [];
?>
<div class="map" id="<?= View::e($id) ?>" data-map="<?= $json ?>"></div>

<noscript>
    <ul class="map-fallback">
        <?php foreach ($points as $point): ?>
            <li>
                <strong><?= View::e((string) ($point['kind'] === 'sos' ? 'SOS' : 'AED')) ?></strong>
                <?= View::e((string) $point['label']) ?> —
                <?= View::e(number_format((float) $point['lat'], 5)) ?>,
                <?= View::e(number_format((float) $point['lng'], 5)) ?>
            </li>
        <?php endforeach; ?>
    </ul>
</noscript>
