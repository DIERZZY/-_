import type { components } from "./schema";

type Schemas = components["schemas"];

export type User = Schemas["User"];
export type Place = Schemas["Place"];
export type Vehicle = Schemas["Vehicle"];
export type TripStatus = Schemas["TripStatus"];
export type BookingStatus = Schemas["BookingStatus"];
export type Coordinates = Schemas["Coordinates"];
export type Stop = Schemas["Stop"];
export type Trip = Schemas["Trip"];
export type Booking = Schemas["Booking"];
export type PayoutDetails = Schemas["PayoutDetails"];
export type ModeratorAccount = Schemas["ModeratorAccount"];
export type Message = Schemas["Message"];
export type Notice = Schemas["Notice"];
export type Report = Schemas["Report"];
export type FuelRate = Schemas["FuelRate"];

export type Rows<T> = { data: T[] };
export type Result<T> = { data: T };
export type Page<T> = Rows<T> & { meta: Schemas["Pagination"] };
export type TripResults = Page<Trip>;
