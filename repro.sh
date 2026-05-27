#!/bin/bash
CONFLICT_JSON='[{"status":"UU","file":"$(whoami)"}]'
echo "Before echo"
echo "conflict_status=$CONFLICT_JSON"
echo "After echo"
