(() => {
    const job = document.querySelector('[data-training-job]');
    if (!job) return;
    const id = job.dataset.trainingJob;
    const state = job.querySelector('[data-job-state]');
    const progress = job.querySelector('progress');
    const description = job.querySelector('[data-job-progress]');
    const page = new URL(window.location.href);
    page.hash = '';
    const statusUrl = new URL(page);
    statusUrl.searchParams.set('training_status', id);
    const labels = { queued: 'Queued', running: 'Running', succeeded: 'Completed', failed: 'Failed' };

    async function poll() {
        if (!job.isConnected) return;
        try {
            const response = await fetch(statusUrl, { cache: 'no-store', signal: AbortSignal.timeout(10000) });
            if (response.redirected || [401, 403, 404].includes(response.status)) {
                description.textContent = 'Progress is unavailable. Reopen Model Training to check this job.';
                return;
            }
            if (!response.ok) throw new Error('Training status unavailable');

            const { status, percent, phase } = await response.json();
            state.textContent = `#${id} · ${labels[status]}`;
            progress.value = percent;
            const summary = `${percent}% · ${phase}`;
            if (description.textContent !== summary) description.textContent = summary;

            if (status === 'succeeded' || status === 'failed') {
                // Load the committed evaluation and history once, using a GET after the training POST.
                setTimeout(() => {
                    if (job.isConnected) window.location.replace(page);
                }, 1500);
                return;
            }
        } catch {
            description.textContent = `${progress.value}% · Reconnecting to training status`;
        }
        setTimeout(poll, 2000);
    }

    poll();
})();
