### Fixed

- **Error pages.** A page load, partial reload or form post that fails (a lost database, a server error, a missing page or no permission) shows the styled error page with the build and a retry action instead of a raw error page in a window-sized modal. An expired session returns to the previous page with a notice, and any other unexpected response shows a notice with a reload.
- **Database wake-up.** Reads of page loads and graph batches wait briefly and reconnect once after MySQL drops the connection ("gone away" or "lost connection"), so a waking database no longer fails the graph.
- **Error reports.** Redacted database errors keep the failing class, SQLSTATE, driver code, the file and line where the query was run, and the route, still without SQL or bound values.
