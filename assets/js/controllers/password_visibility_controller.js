import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['input', 'button', 'icon'];

    connect() {
        this.hide();
        this.buttonTarget.hidden = false;
    }

    disconnect() {
        if (this.hasInputTarget && this.hasButtonTarget && this.hasIconTarget) {
            this.hide();
            this.buttonTarget.hidden = true;
        }
    }

    toggle() {
        this.setVisible(this.inputTarget.type === 'password');
    }

    hide() {
        this.setVisible(false);
    }

    setVisible(visible) {
        this.inputTarget.type = visible ? 'text' : 'password';
        this.iconTarget.classList.toggle('us-lock', !visible);
        this.iconTarget.classList.toggle('us-lock-open', visible);
        const label = visible ? 'Masquer le mot de passe' : 'Afficher le mot de passe';
        this.buttonTarget.setAttribute('aria-label', label);
        this.buttonTarget.title = label;
    }
}
