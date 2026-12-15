---
title: Accessibility
description: "Keyboard controls, accessibility checks and remaining device tests for Outpost 1.1.1."
---

In Outpost 1.1.1, you can use the keyboard to switch composer modes and return to Home. Outpost targets WCAG 2.2 Level AA. The tests below cover specific interactions. Outpost makes no claim of conformance.

## The surfaces that matter

- **The composer app at `/post`:** the main interface, with its header, tabs, form fields, photo upload, syndication chips, Home launcher, Preferences sheet, and status messages.
- **wp-admin pages:** the Outpost pages (bookmarklets and composer defaults, Settings tabs, Appearance, OAuth Connections, iOS Shortcut) use standard WordPress admin markup: form tables, nav tabs, and notices.
- **The block editor sidebar:** the Outpost panel and its **Add from connected platforms** picker.
- **Frontend output:** the `u-syndication` links Outpost adds sit inside a `hidden` element, so they add nothing to the visible page or the accessibility tree.

## What's in place

The target is WCAG 2.2 Level AA. These come from the code and from the accessibility entries in the [changelog](https://github.com/courtneyr-dev/outpost/blob/main/CHANGELOG.md), including the 1.0.22 WCAG 2.2 AA source review:

- **Structure.** The composer has one main heading and a group of buttons named “Composer modes.” Press Tab to move between buttons and Enter or Space to choose a mode. The page title names the current mode, such as “Reply – Outpost.”
- **Native controls:** buttons, links, and radio buttons, not click-handling `div` elements. Choices in Preferences are native radio groups and a native select. Home's cards are native buttons.
- **Focus:** a visible focus ring with at least 3:1 contrast in every scheme. Drawers keep focus inside while open, and a closed drawer is inert (1.0.24).
- **Touch targets:** at least 44px. Style and type choices are at least 44px tiles: Post's five styles are icon-and-label tiles, and Reply's and Doing's long type lists are tiles that wrap so every type stays visible (1.0.25). Home's cards and the "← Home" link are native buttons at least 44px tall.
- **Status messages.** Each mode keeps its message regions in the page and updates their text. Urgent errors use `role="alert"`. Routine notices use `role="status"`.
- **Labels:** every input has a label, link text matches the visible text, and links that open a new tab say so to screen readers.
- **Language:** the page language comes from your site's locale.
- **Contrast:** the Outpost Default colors are tested against WCAG 2.2 AA (4.5:1 for text; 3:1 for borders, focus, and the logo). Under Use Site Theme, Outpost checks your theme's text, button, link, border, and focus colors at the same thresholds and adjusts the ones that fall short. Token overrides you mark "override anyway" skip that check.
- **Disabled buttons** keep their contrast: they use dedicated colors instead of lowered opacity (1.0.24). A disabled publish button has a line above it that names the missing required fields, so the reason isn't only visual (1.0.25).

Two behaviors also help the content you publish: photo posts require alt text (the post won't submit without it, and a separate control marks an image as decorative), and Outpost links to the Accessibility Checker report after each post when that plugin is active.

## What the tests cover

The [composer accessibility tests](https://github.com/courtneyr-dev/outpost/blob/45bc5da707642e547be5699691e9ef1f6db16e85/tests/web-testing/specs/a11y.spec.ts) use Playwright and axe to check Home, the post form, Preferences, About, error messages and sign-in. Keyboard checks on desktop and an emulated phone confirmed that focus stays on the selected mode button and returns to the Home heading when you choose Home.

## What still needs testing

- **Screen readers on phones.** Check VoiceOver on iOS and TalkBack on Android. Verify spoken labels, focus changes and error announcements on each device.
- **The repository checklist** at [docs/accessibility/A11Y-CHECKLIST.md](https://github.com/courtneyr-dev/outpost/blob/main/docs/accessibility/A11Y-CHECKLIST.md) records a full audit at version 0.1.8 and needs a re-audit against 1.0.24.

## Reporting accessibility issues

Accessibility reports are bug reports. Open an issue at [github.com/courtneyr-dev/outpost/issues](https://github.com/courtneyr-dev/outpost/issues) with the assistive technology, browser, device, and composer tab involved.
