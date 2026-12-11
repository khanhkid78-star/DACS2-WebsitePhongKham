<?php
require_once __DIR__ . '/../../helpers/Auth.php';
Auth::checkRole(array('admin'));
require_once __DIR__ . '/../partials/header.php';
require_once __DIR__ . '/../partials/navbar.php';
?>

<div class="page-head">
    <div>
        <h2>Thống kê</h2>
        <p class="lead">Tháng để theo dõi vận hành. Quý để xem xu hướng 2 năm. Doanh thu chỉ tính hóa đơn đã thu.</p>
    </div>
    <div class="actions">
        <button class="btn-navy" type="button" data-grain="month">Theo tháng</button>
        <button class="btn-ghost" type="button" data-grain="quarter">Theo quý</button>
    </div>
</div>

<div class="stat-grid">
    <div class="card"><p class="lead">Bác sĩ</p><h2><?php echo (int) $staff['doctors']; ?></h2></div>
    <div class="card"><p class="lead">Y tá</p><h2><?php echo (int) $staff['nurses']; ?></h2></div>
    <div class="card"><p class="lead">Lễ tân</p><h2><?php echo (int) $staff['receptionists']; ?></h2></div>
    <div class="card"><p class="lead">Bệnh nhân</p><h2><?php echo (int) $staff['patients']; ?></h2></div>
</div>

<div class="chart-grid">
    <div class="card"><h3>Doanh thu đã thu</h3><div class="chart-box"><canvas id="chart-revenue"></canvas></div></div>
    <div class="card"><h3>Bệnh nhân mới</h3><div class="chart-box"><canvas id="chart-patients"></canvas></div></div>
    <div class="card"><h3>Hồ sơ bệnh án</h3><div class="chart-box"><canvas id="chart-records"></canvas></div></div>
    <div class="card"><h3>Lượt khám</h3><div class="chart-box"><canvas id="chart-visits"></canvas></div></div>
</div>

<script>
window.__statCache = {};
window.__statGrain = "month";
function loadGrain(grain) {
    var saved = sessionStorage.getItem("pk-stats-" + grain);
    if (saved) {
        try { window.__statCache[grain] = JSON.parse(saved); } catch (e) {}
        if (window.__statGrain === grain && window.__drawStats) window.__drawStats(window.__statCache[grain]);
    }
    fetch("/index.php?action=admin_stats_data&grain=" + grain, { credentials: "same-origin" })
        .then(function (res) { return res.json(); })
        .then(function (data) {
            window.__statCache[grain] = data;
            try { sessionStorage.setItem("pk-stats-" + grain, JSON.stringify(data)); } catch (e) {}
            if (window.__statGrain === grain && window.__drawStats) window.__drawStats(data);
        });
}
loadGrain("month");
</script>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js" defer></script>
<script defer>
var statCharts = {};
window.__drawStats = function (data) {
    if (!window.Chart || !data) return;
    function one(id, label, values, color) {
        var canvas = document.getElementById(id);
        var chart = statCharts[id];
        if (chart) {
            chart.data.labels = data.labels;
            chart.data.datasets[0].data = values;
            chart.update("none");
            return;
        }
        statCharts[id] = new Chart(canvas, {
            type: id === "chart-revenue" ? "line" : "bar",
            data: { labels: data.labels, datasets: [{ label: label, data: values, borderColor: color, backgroundColor: color, borderWidth: 2, pointRadius: 2 }] },
            options: {
                animation: false,
                responsive: true,
                maintainAspectRatio: false,
                devicePixelRatio: 1,
                plugins: { legend: { display: false } },
                scales: {
                    y: {
                        beginAtZero: true,
                        ticks: {
                            maxTicksLimit: 6,
                            callback: function (v) {
                                return id === "chart-revenue" ? Number(v).toLocaleString("vi-VN") : v;
                            }
                        }
                    }
                }
            }
        });
    }
    one("chart-revenue", "Đã thu", data.revenue, "#0a3a6b");
    one("chart-patients", "Bệnh nhân mới", data.patients, "#c24e12");
    one("chart-records", "Bệnh án", data.records, "#1e5b32");
    one("chart-visits", "Lượt khám", data.visits, "#5c7ea3");
};
document.querySelectorAll("[data-grain]").forEach(function (btn) {
    btn.addEventListener("click", function () {
        var grain = btn.getAttribute("data-grain");
        window.__statGrain = grain;
        document.querySelectorAll("[data-grain]").forEach(function (other) {
            other.className = other === btn ? "btn-navy" : "btn-ghost";
        });
        loadGrain(grain);
    });
});
</script>

<?php require_once __DIR__ . '/../partials/footer.php'; ?>