<?php /* Closes the admin layout opened in admin-header.php (content, page and shell containers). */ ?>
        </div>
    </div>
</div>
<script>
// While an admin page is open, check every 5 seconds for orders whose delivery timer ran out.
// The check itself sends the "Order Received" email and completes the order; order pages then refresh.
(function () {
    var cls = document.body.className, refresh = /admin-page-(orders|order-detail|index)\b/.test(cls);
    var url = <?= json_encode(app_url('admin/process-deliveries.php')) ?>;
    var cd = document.getElementById('delivery-countdown');
    if (cd) {
        var left = parseInt(cd.textContent, 10) || 0;
        setInterval(function () { if (left > 0) cd.textContent = --left; }, 1000);
    }
    function poll() {
        fetch(url, { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (!refresh || !d) return;
                if (d.processed > 0) location.replace(location.href);
            })
            .catch(function () {});
    }
    setInterval(poll, 5000);
})();
</script>
