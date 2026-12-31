#!/bin/bash
# SPDX-License-Identifier: GPL-2.0-only
# The plugin manager has registered the plugin by the time its post-hook runs.
[[ $1 == plugin && $3 == unraid-rtl8127.plg && -z $4 ]] || exit 0
case "$2" in
    install|update)
        /bin/bash /usr/local/sbin/update_cron
        /usr/bin/php /usr/local/emhttp/plugins/unraid-rtl8127/driver.php refresh 2>&1 | /usr/bin/logger -t unraid-rtl8127
        ;;
esac
exit 0
