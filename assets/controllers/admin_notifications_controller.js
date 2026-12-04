import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['count'];
    static values = { url: String, label: String };

    connect() {
        this.refresh = this.refresh.bind(this);
        this.timer = setInterval(this.refresh, 30000);
        document.addEventListener('visibilitychange', this.refresh);
    }

    disconnect() {
        clearInterval(this.timer);
        document.removeEventListener('visibilitychange', this.refresh);
        this.request?.abort();
    }

    async refresh() {
        if (document.hidden || this.busy) return;
        const url = new URL(this.urlValue, window.location.href);
        if (url.origin !== window.location.origin) return;
        this.busy = true;
        this.request = new AbortController();
        try {
            const response = await fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json', 'Turbo-Frame': 'admin-notifications' }, signal: this.request.signal });
            if (response.redirected || response.status === 401 || response.status === 403) {
                clearInterval(this.timer);
                return;
            }
            if (!response.ok || !response.headers.get('Content-Type')?.includes('application/json')) return;
            const data = await response.json();
            if (!Number.isSafeInteger(data.unread) || data.unread < 0) return;
            this.countTarget.textContent = data.unread > 99 ? '99+' : String(data.unread);
            this.countTarget.hidden = data.unread === 0;
            this.element.setAttribute('aria-label', this.labelValue.replace('%count%', String(data.unread)));
        } catch { /* Transient network errors leave the last count and retry on the next tick. */ }
        finally { this.busy = false; }
    }
}
