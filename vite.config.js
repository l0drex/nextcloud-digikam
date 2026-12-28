import { createAppConfig } from '@nextcloud/vite-config'

export default createAppConfig({ main: 'src/main.js' }, {
	// One stylesheet, loaded by the page
	config: { build: { cssCodeSplit: false, sourcemap: false } },
	extractLicenseInformation: { overwriteLicenses: { filemetadata: 'AGPL-3.0-or-later' } },
})
