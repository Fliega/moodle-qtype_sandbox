# Contributing

Thanks for wanting to help. Bug reports, ideas and pull requests are all welcome.

## Reporting bugs and asking for features

Open an issue using one of the templates. For bugs, the Moodle version, the plugin version and the steps to reproduce
make a big difference.

## Pull requests

1. Fork the repository and create a branch from `main`, for example `fix/csv-import` or `feature/jq-paths`.
2. Keep the change focused on one thing.
3. Follow the [Moodle coding style](https://moodledev.io/general/development/policies/codingstyle). Language strings go in
   `lang/en/qtype_sandbox.php`, in alphabetical order.
4. Add or update PHPUnit or Behat tests for what you changed.
5. If you change `amd/src`, rebuild `amd/build` from your Moodle root with `npx grunt amd --root=question/type/sandbox`.
6. Update `CHANGELOG.md`, and `UPGRADING.md` if you change an API or the database.
7. Open one pull request per change against `main`, with a descriptive title, and describe what it changes and how you
   tested it.

Only the repository owner merges pull requests (squash), once CI passes.

GitHub Actions runs moodle-plugin-ci on every pull request (code style, PHPDoc, Mustache, Grunt, PHPUnit and Behat on
Moodle 4.5 to 5.3 and Moodle main). Please make sure it passes; you can run the same checks locally with
[moodle-plugin-ci](https://moodlehq.github.io/moodle-plugin-ci/).

## Running the tests locally

From your Moodle root, after setting up PHPUnit and Behat as described on moodledev.io:

```
vendor/bin/phpunit --testsuite qtype_sandbox_testsuite
php admin/tool/behat/cli/run.php --tags=@qtype_sandbox
```

## Code of conduct

Everyone taking part is expected to follow the [code of conduct](CODE_OF_CONDUCT.md).

## License

By contributing you agree that your work is released under the GNU GPL v3 or later, like the rest of the plugin.
