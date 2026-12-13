import type { NextConfig } from "next";

const api = process.env.INTERNAL_API_URL ?? "http://127.0.0.1:18083";
const config: NextConfig = {
  output: "standalone",
  poweredByHeader: false,
  async rewrites() {
    return [
      { source: "/api/:path*", destination: api + "/api/:path*" },
      { source: "/sanctum/:path*", destination: api + "/sanctum/:path*" },
      { source: "/maps/:path*", destination: api + "/maps/:path*" },
    ];
  },
};

export default config;
