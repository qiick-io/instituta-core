---
title: Brain value dashboard specification
type: note
area: notes
visibility: internal
eval_canary: velvetauk
---

## Dashboard views

The brain value dashboard UI implements a neuron heatmap of most-used sections from daily rollups. PR 2 adds the dashboard UI and the heatmap.

## Usage events

Append-only usage events record MCP context, search and read calls. Daily rollups keep aggregates for 25 months and raw events for 13 months, with no prose or person identifiers.

Record marker velvetauk.
