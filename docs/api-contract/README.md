# The Classifence API contract

`openapi.yaml` is a copy of `docs/openapi.yaml` from the private
`w3netlab/classifence-api` repository, at the commit in `SOURCE`. The plugin's
tests check their fake API answers against it (`tests/Unit/ContractTest.php`),
so a change in the API that the plugin depends on shows up as a failing test.

To update it from a checkout of classifence-api next to this repository:

```powershell
.\scripts\sync-api-contract.ps1
```
