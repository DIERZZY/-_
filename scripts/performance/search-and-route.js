import http from "k6/http";
import { check, sleep } from "k6";

const config = {
  api: __ENV.POPUTI_API ?? "http://127.0.0.1:18483",
  router: __ENV.POPUTI_OSRM ?? "http://127.0.0.1:5000",
  from: __ENV.POPUTI_FROM_ID,
  to: __ENV.POPUTI_TO_ID,
  date: __ENV.POPUTI_SEARCH_DATE,
  result: __ENV.POPUTI_SUMMARY ?? "performance-results.json",
};

if (!config.from || !config.to || !config.date) {
  throw new Error("Provide fixture place IDs and the local pickup date.");
}

export const options = {
  vus: 30,
  duration: __ENV.POPUTI_DURATION ?? "10m",
  thresholds: {
    http_req_failed: ["rate<0.01"],
    checks: ["rate>0.99"],
    "http_req_duration{operation:search}": ["p(95)<500"],
    "http_req_duration{operation:route}": ["p(95)<3000"],
  },
};

const search = "/api/v1/trips?from_id=" + config.from + "&to_id=" + config.to + "&date=" + config.date + "&seats=1&limit=10";
const route = "/route/v1/driving/60.605700,56.838930;61.932900,56.418500;65.341100,55.441300?overview=false&exclude=toll";

export default function mixedWorkload() {
  if (__ITER % 4 === 3) {
    const response = http.get(config.router + route, { tags: { operation: "route" } });
    check(response, { "route returns ordered road legs": (value) => value.status === 200 && value.json("routes.0.legs").length === 2 });
  } else {
    const response = http.get(config.api + search, { tags: { operation: "search" }, headers: { Accept: "application/json" } });
    check(response, { "pickup-day search returns results": (value) => value.status === 200 && value.json("meta.total") > 0 });
  }
  // Keep the shared local IP inside the public per-minute limit.
  sleep(15 + (__VU % 4));
}

export function handleSummary(data) {
  return {
    [config.result]: JSON.stringify(data, null, 2),
    stdout: JSON.stringify({
      searchP95: data.metrics["http_req_duration{operation:search}"]?.values["p(95)"],
      routeP95: data.metrics["http_req_duration{operation:route}"]?.values["p(95)"],
      requests: data.metrics.http_reqs?.values.count,
      failedRate: data.metrics.http_req_failed?.values.rate,
    }) + "\n",
  };
}
