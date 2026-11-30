# Install and update NOVA for Statamic

Use Composer in the CMS project. The build environment needs PHP 8.3 or compatible PHP 8.x, the cURL and Sodium extensions, and read access to the private repository. The delivery worker also needs access to the PHP CLI and persistent private storage.

```sh
composer config repositories.nova vcs https://github.com/InSpace-GEO/nova-statamic-addon
composer require "inspace/nova-statamic-addon:^1.0"
```

Configure GitHub read credentials in your build environment's Composer authentication store. Commit the project manifest and lockfile, then deploy using `composer install`. Laravel discovers the add-on through its service provider. Run the project’s usual deployment and cache refresh steps, then open NOVA in the Statamic control panel.

For future 1.x updates, run `composer update inspace/nova-statamic-addon` in the build environment. Review the lockfile changes, test a draft with the saved layout, and deploy through the same process. Preserve the CMS's NOVA private storage and encryption configuration across deployments.

## Install the release ZIP

Download the package ZIP and its matching `.sha256` file from [Releases](https://github.com/InSpace-GEO/nova-statamic-addon/releases), or ask your NOVA contact for both files. For 1.0.1, verify the download with `sha256sum -c nova-statamic-addon-1.0.1.zip.sha256`. Extract the ZIP into `packages/nova-statamic-addon` in your CMS project so that the package's `composer.json` is directly inside that directory.

From the project root, register the extracted package at its release version and install it:

```sh
composer config --json repositories.nova '{"type":"path","url":"packages/nova-statamic-addon","options":{"symlink":false,"versions":{"inspace/nova-statamic-addon":"1.0.1"}}}'
composer require "inspace/nova-statamic-addon:^1.0"
```

Laravel discovers the add-on automatically. Keep the extracted package available to subsequent builds. To update from another ZIP, replace its contents, set the new release version in the path repository and run `composer update inspace/nova-statamic-addon`.
