

import Alpine from 'alpinejs';
import { enableAllTabIndents } from './tab-indent';
import { enableMoneyInputs } from './money-input';
import { enableLazySelects } from './lazy-select';
import { enableLazyDetails } from './lazy-details';
import { enableOpenDetailsForHash } from './open-details-for-hash';

window.Alpine = Alpine;

Alpine.start();

enableAllTabIndents();
enableMoneyInputs();
enableLazySelects();
enableLazyDetails();
enableOpenDetailsForHash();
