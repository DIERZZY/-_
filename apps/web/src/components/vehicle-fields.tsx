import type { Vehicle } from "@/lib/types";

export function vehicleFromForm(form: FormData) {
  return {
    make: String(form.get("make") ?? ""),
    model: String(form.get("model") ?? ""),
    color: String(form.get("color") ?? ""),
    seats: Number(form.get("seats")),
    fuel_type: form.get("fuel_type") === "diesel" ? "diesel" as const : "petrol" as const,
    consumption_ml: Math.round(Number(form.get("consumption")) * 1000),
  };
}

export function VehicleFields({ vehicle, disabled, onChange, onSeatsChange }: {
  vehicle?: Partial<Vehicle>;
  disabled?: boolean;
  onChange?: () => void;
  onSeatsChange?: (seats: number) => void;
}) {
  return <fieldset className="grid-two" aria-label="Характеристики автомобиля" disabled={disabled} onChange={onChange}>
    <label className="field">Марка<input className="input" name="make" defaultValue={vehicle?.make} required maxLength={60} /></label>
    <label className="field">Модель<input className="input" name="model" defaultValue={vehicle?.model} required maxLength={60} /></label>
    <label className="field">Цвет<input className="input" name="color" defaultValue={vehicle?.color} required maxLength={40} /></label>
    <label className="field">Пассажирские места<input className="input" name="seats" type="number" defaultValue={vehicle?.seats ?? 3}
      required min={1} max={8} onChange={(event) => onSeatsChange?.(event.currentTarget.valueAsNumber)} /></label>
    <label className="field">Топливо<select className="select" name="fuel_type" defaultValue={vehicle?.fuel_type ?? "petrol"}><option value="petrol">Бензин</option><option value="diesel">Дизель</option></select></label>
    <label className="field">Расход, л/100 км<input className="input" name="consumption" type="number" step=".001"
      defaultValue={vehicle?.consumption_ml === undefined ? 8 : vehicle.consumption_ml / 1000} required min={2} max={80} /></label>
  </fieldset>;
}
