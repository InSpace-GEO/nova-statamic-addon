# Install and update NOVA for Statamic

Use Composer in the CMS project. The build environment needs PHP 8.3 or compatible PHP 8.x, the cURL and Sodium extensions, and read access to the private repository. The delivery worker also needs access to the PHP CLI and persistent private storage.

```sh
composer config repositories.nova vcs https://github.com/InSpace-GEO/nova-statamic-addon
composer require "inspace/nova-statamic-addon:^1.0"
```

Configure GitHub read credentials in your build environment's Composer authentication store. Commit the project manifest and lockfile, then deploy using `composer install`. Laravel discovers the add-on through its service provider. Run the project’s usual deployment and cache refresh steps, then open NOVA in the Statamic control panel.

For future 1.x updates, run `composer update inspace/nova-statamic-addon` in the build environment. Review the lockfile changes, test a draft with the saved layout, and deploy through the same process. Preserve the CMS's NOVA private storage and encryption configuration across deployments.
