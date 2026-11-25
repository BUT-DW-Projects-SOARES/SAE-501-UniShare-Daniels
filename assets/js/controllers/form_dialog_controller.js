import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['dialog', 'form'];

    open() {
        this.dialogTarget.showModal();
    }

    close() {
        if (this.hasDialogTarget && this.dialogTarget.open) {
            this.dialogTarget.close();
        }
        this.resetForm();
    }

    resetForm() {
        if (this.hasFormTarget) {
            this.formTarget.reset();
        }
    }

    disconnect() {
        this.close();
    }
}
