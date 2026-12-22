# Style guide

These rules keep every page looking like the rest of the Pelican panel, on a phone as well as on a desktop.

## Building blocks
- Use Filament's own components (tables, sections, callouts, badges, stats, modals, notifications). Only write a
  Blade view for something Filament has no component for, such as the map or a progress bar.
- Tables: `->stackedOnMobile()`, so rows become cards on a phone. Nothing on a page may scroll sideways except a tab bar.
- Hide a column when no row has anything to show in it. An empty heading on every card is noise.
- Forms: `->columns(['default' => 1, 'sm' => 2, 'xl' => 3 or 4])`. Give `columnSpan()` breakpoints too.
- Fold rarely used fields into a collapsed "Advanced" section.

## Buttons
- Every button shows its label; phones have no tooltips. Wrap actions in `LabeledActions::header()`, `row()` or `menu()`.
  Only arrows and the three-dot menu may be icons alone, and they still need a label for screen readers.
- One `primary` button per group. Everything else is `gray`; `danger` is only for deleting or disconnecting players.
- At most four buttons in a page header; the rest go in "More", with destructive items last.
- Menu labels: about 20 characters, so they are not cut off.
- Ask for confirmation before anything that deletes, restarts or starts a real backup.

## Colour and shape
- Colours come from the panel's theme: `var(--primary-500)`, `var(--gray-500)` and so on. No fixed colour codes.
- No glow, gradients, blur, text shadows, animated stripes or shadows of our own.
- Status colours: green = done, blue = busy, amber = needs attention, red = failed. Always with a word next to it.
- Every page must work in light and dark mode.

## Words
- Say what happens: "Activate", "Run now", "Next backup". Avoid jargon such as "cron" outside Advanced fields.
- An error says what went wrong and what to do about it.

## Check before a release
Look at every changed page at 360, 768 and 1280 pixels wide, in light and dark mode, and tap through each action.
