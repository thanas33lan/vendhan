#!/bin/bash
# Morning notification in the browser for one or more Billora sites on the same server: runs
# tools/morning_brief.php of each site. Cron runs it every 15 minutes; morning_brief.php sends at most
# once a day, after the time set on Reminders → Cheques & To-dos → Morning notification.
#
#   tools/morning_all.sh [-l LOGFILE] SITE_FOLDER [SITE_FOLDER ...]
#
#   -l LOGFILE   append the output to LOGFILE and write the time of this run to LOGFILE.last
#                (morning_brief.php prints only when it sends or something fails, so LOGFILE.last
#                shows that cron is running)
#   PHP=...      PHP to use (default: php on the PATH, else /usr/bin/php)
#
# Cron, every 15 minutes:  */15 * * * * /bin/bash /path/to/site/tools/morning_all.sh -l ~/morning.log /path/to/site1 /path/to/site2

log=""
if [ "$1" = "-l" ]; then log="$2"; shift 2; fi
if [ $# -eq 0 ]; then echo "usage: $0 [-l LOGFILE] SITE_FOLDER [SITE_FOLDER ...]" >&2; exit 2; fi
php="${PHP:-$(command -v php || echo /usr/bin/php)}"

for site in "$@"; do
  script="${site%/}/tools/morning_brief.php"
  if [ ! -f "$script" ]; then msg="[$(date '+%F %T')] no tools/morning_brief.php in $site"
  else msg=$("$php" "$script" 2>&1); fi
  [ -z "$msg" ] && continue
  if [ -n "$log" ]; then echo "$msg" >> "$log"; else echo "$msg"; fi
done

[ -n "$log" ] && date '+%F %T %Z' > "$log.last"
exit 0
