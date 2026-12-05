#!/bin/sh
# Echoes Git username/password from child-process env vars. Never logs.
case "$1" in
  *Username*|*username*)
    printf '%s' "${INSTITUTA_GIT_ASKPASS_USERNAME-}"
    ;;
  *)
    printf '%s' "${INSTITUTA_GIT_ASKPASS_PASSWORD-}"
    ;;
esac
