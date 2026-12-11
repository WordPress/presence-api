# Accessibility

This plugin aims to meet the [WordPress accessibility coding standards](https://make.wordpress.org/core/handbook/best-practices/coding-standards/accessibility-coding-standards/), which target WCAG 2.2 level AA.

Pull requests run axe-core's WCAG 2.2 A and AA rules on this plugin's markup in its end-to-end tests, and any failure fails the build.

## Reporting a barrier

Open an issue that says what you were trying to do, what stopped you, and which browser and assistive technology you were using.

## Changing something people see

Anything a person sees or operates should work with a keyboard alone, tell screen reader users when it changes, and meet AA contrast, and a pull request that changes it should say how that was checked.

For help, ask in #accessibility on [WordPress Slack](https://make.wordpress.org/chat/).
