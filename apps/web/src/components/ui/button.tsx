import { Slot } from "@radix-ui/react-slot";
import type { ComponentProps } from "react";
import { cn } from "@/lib/classes";

type ButtonProps = ComponentProps<"button"> & { asChild?: boolean; variant?: "primary" | "outline" | "quiet" | "danger" };

// Radix Slot lets a navigation link keep its native semantics and use button styling.
export function Button({ asChild, variant = "primary", className, ...props }: ButtonProps) {
  const Component = asChild ? Slot : "button";
  return <Component className={cn("button button-" + variant, className)} {...props} />;
}
