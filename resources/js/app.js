

import Alpine from 'alpinejs';
import { enableAllTabIndents } from './tab-indent';
import { enableMoneyInputs } from './money-input';
import { enableLazySelects } from './lazy-select';
import { enableLazyDetails } from './lazy-details';
import { enableOpenDetailsForHash } from './open-details-for-hash';
import { enableTenantGroupFilters } from './tenant-group-filter';
import { enableBackupRuns } from './backup-runs';

window.Alpine = Alpine;

Alpine.start();

enableAllTabIndents();
enableMoneyInputs();
enableLazySelects();
enableLazyDetails();
enableOpenDetailsForHash();
enableTenantGroupFilters();
enableBackupRuns();
