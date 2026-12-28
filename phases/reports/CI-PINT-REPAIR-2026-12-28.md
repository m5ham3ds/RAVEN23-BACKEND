## CI repair — Pint style

The Docker job for `8b807f0` completed its portable runtime validation and all **297 feature tests / 3,077 assertions passed**, including the new release and device-access tests. It stopped at Pint because `ConfigBootstrapController` used fully qualified Facade class names inside methods.

This repair imports `DB` and `Schema` conventionally and uses the imported Facades. No application behavior or gate is weakened.
