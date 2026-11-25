import 'bootstrap/dist/css/bootstrap.min.css';
import '../styles/bootstrap-iut.css';
import '../styles/unistra-font.css';
import '../styles/unistra-symbol.css';
import '../styles/style.css';
import { startStimulusApp } from '@symfony/stimulus-bundle';
import { config, navigator } from '@hotwired/turbo';
import { confirmAction, confirmNonTurboForms } from './features/confirmations.js';
import { preservePageScroll } from './core/page-scrollbar.js';

config.forms.confirm = (message) => confirmAction(message);
confirmNonTurboForms();
preservePageScroll(navigator);

startStimulusApp();
