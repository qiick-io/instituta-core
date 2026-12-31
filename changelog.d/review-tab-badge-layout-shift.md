### Fixed

- Review tabs and the sidebar review badge keep their count pills visible while deferred review totals load, using the last known scope counts or the shared `@qiick/count-badge-skeleton` placeholder (reduced-motion-safe pulse, one tab-row loading label) so the tab row no longer shifts sideways when numbers arrive. Rescued deferred `review` props stop pulsing and hide empty badges.
