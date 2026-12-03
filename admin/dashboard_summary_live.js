(() => {
    const pendingNewbornTable = document.getElementById('pendingNewbornTableBody');
    const pendingMaternalTable = document.getElementById('pendingMaternalTableBody');
    if (!pendingNewbornTable || !pendingMaternalTable) return;

    function hasActiveEdits() {
        const newbornModal = document.getElementById('newbornVerifyModal');
        const maternalModal = document.getElementById('verifyModal');
        if ((newbornModal && newbornModal.style.display === 'block')
            || (maternalModal && maternalModal.style.display === 'block')) {
            return true;
        }

        return Array.from(document.querySelectorAll('#maternalScheduleList input[type="date"], #infantScheduleList input[type="date"]'))
            .some(input => input.value !== '' || input === document.activeElement);
    }

    function setText(id, value) {
        const element = document.getElementById(id);
        if (element) element.textContent = String(value ?? '');
    }

    async function refreshDashboard() {
        if (document.visibilityState === 'hidden' || hasActiveEdits()) return;

        try {
            const response = await fetch('fetch_dashboard_data.php', {
                credentials: 'same-origin',
                cache: 'no-store',
                headers: { Accept: 'application/json' }
            });
            const data = await response.json();
            if (!response.ok || data.error) {
                throw new Error(data.error || 'Unable to refresh admin dashboard.');
            }

            setText('statTotalPatients', data.total_patients);
            setText('statMaternal', data.total_pregnant);
            setText('statInfants', data.total_newborns);
            setText('statPending', data.pending_reschedule_count);

            const pendingCount = Math.max(0, Number(data.pending_reschedule_count) || 0);
            setText('pendingApprovalNote', pendingCount + (pendingCount === 1 ? ' pending request' : ' pending requests'));
            setText('pendingNewbornCount', data.pending_newborn_count);
            setText('pendingMaternalCount', data.pending_maternal_count);

            pendingNewbornTable.innerHTML = data.pending_newborns_html;
            pendingMaternalTable.innerHTML = data.pending_maternal_html;

            const updatedAt = new Date(data.updated_at);
            if (!Number.isNaN(updatedAt.getTime())) {
                const lastUpdated = document.getElementById('dashboardLastUpdated');
                if (lastUpdated) {
                    lastUpdated.dateTime = updatedAt.toISOString();
                    lastUpdated.textContent = updatedAt.toLocaleTimeString('en-PH', {
                        timeZone: 'Asia/Manila',
                        hour: 'numeric',
                        minute: '2-digit',
                        second: '2-digit',
                        hour12: true
                    });
                }
            }
        } catch (error) {
            console.error('Admin dashboard refresh failed:', error);
        }
    }

    refreshDashboard();
    window.setInterval(refreshDashboard, 30000);
})();
