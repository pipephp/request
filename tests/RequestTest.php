<?php

use Pipe\Request;
use Pipe\UploadedFile;

function req(array $server = [], array $query = [], array $post = [], ?string $body = null, array $cookies = [], array $files = []): Request
{
    return new Request($query, $post, $server, $cookies, $files, $body);
}

it("returns the shared instance from request()", function () {
    expect(request())->toBeInstanceOf(Request::class)->toBe(request());
});

it("snapshots the superglobals", function () {
    $_GET = ["a" => "1"];
    $_POST = ["p" => "v"];
    $_SERVER["REQUEST_METHOD"] = "post";
    $_SERVER["REQUEST_URI"] = "/x?a=1";
    $_COOKIE = ["c" => "k"];

    $r = Request::fromGlobals();
    $_GET = [];

    expect($r->get("a"))->toBe("1");
    expect($r->post("p"))->toBe("v");
    expect($r->method())->toBe("POST");
    expect($r->path())->toBe("/x");
    expect($r->cookie("c"))->toBe("k");
});

describe("method and uri", function () {
    it("upper-cases the method and defaults to GET", function () {
        expect(req(["REQUEST_METHOD" => "patch"])->method())->toBe("PATCH");
        expect(req()->method())->toBe("GET");
    });

    it("supports every common method", function (string $m) {
        expect(req(["REQUEST_METHOD" => $m])->method())->toBe($m);
    })->with(["GET", "POST", "PUT", "PATCH", "DELETE", "HEAD", "OPTIONS"]);

    it("separates the path from the query string", function () {
        $r = req(["REQUEST_URI" => "/folder/a,1.html?dir=2#frag"], ["dir" => "2"]);
        expect($r->uri())->toBe("/folder/a,1.html?dir=2#frag");
        expect($r->path())->toBe("/folder/a,1.html");
        expect($r->get("dir"))->toBe("2");
    });

    it("keeps the path percent-encoded", function () {
        expect(req(["REQUEST_URI" => "/a%2Fb?x"])->path())->toBe("/a%2Fb");
    });

    it("defaults the path to /", function () {
        expect(req()->path())->toBe("/");
        expect(req(["REQUEST_URI" => "?q=1"])->path())->toBe("/");
    });
});

describe("query and form data", function () {
    it("returns null or the default for a missing key", function () {
        $r = req([], ["a" => "1"], ["b" => "2"]);
        expect($r->get("missing"))->toBeNull();
        expect($r->get("missing", "d"))->toBe("d");
        expect($r->post("missing"))->toBeNull();
        expect($r->post("missing", 0))->toBe(0);
    });

    it("returns everything without a key", function () {
        $r = req(["REQUEST_METHOD" => "POST"], ["a" => "1"], ["b" => "2"]);
        expect($r->get())->toBe(["a" => "1"]);
        expect($r->query())->toBe(["a" => "1"]);
        expect($r->post())->toBe(["b" => "2"]);
    });

    it("returns empty arrays when there is no data", function () {
        expect(req()->get())->toBe([]);
        expect(req()->post())->toBe([]);
    });

    it("parses url-encoded bodies of PUT, PATCH and DELETE", function (string $m) {
        $r = req(["REQUEST_METHOD" => $m, "CONTENT_TYPE" => "application/x-www-form-urlencoded; charset=UTF-8"], body: "name=Ann&tags%5B%5D=a");
        expect($r->post("name"))->toBe("Ann");
        expect($r->post("tags"))->toBe(["a"]);
    })->with(["PUT", "PATCH", "DELETE"]);

    it("does not parse bodies of other content types as form data", function () {
        $r = req(["REQUEST_METHOD" => "PUT", "CONTENT_TYPE" => "text/plain"], body: "name=Ann");
        expect($r->post())->toBe([]);
    });
});

describe("json", function () {
    it("decodes a JSON body", function () {
        $r = req(["REQUEST_METHOD" => "POST", "CONTENT_TYPE" => "application/json"], body: '{"name":"Ann","n":2}');
        expect($r->json())->toBe(["name" => "Ann", "n" => 2]);
        expect($r->json("name"))->toBe("Ann");
        expect($r->json("missing", "d"))->toBe("d");
        expect($r->isJson())->toBeTrue();
        expect($r->input("n"))->toBe(2);
    });

    it("treats an empty body as an empty object", function () {
        expect(req(body: "")->json())->toBe([]);
    });

    it("returns scalar JSON bodies whole", function () {
        $r = req(body: "42");
        expect($r->json())->toBe(42);
        expect($r->json("k", "d"))->toBe("d");
    });

    it("throws on malformed JSON", function () {
        req(body: "{nope")->json();
    })->throws(JsonException::class);

    it("recognises +json content types", function () {
        expect(req(["CONTENT_TYPE" => "application/vnd.api+json"])->isJson())->toBeTrue();
        expect(req(["CONTENT_TYPE" => "text/html"])->isJson())->toBeFalse();
    });

    it("uses form data for input() when the body is not JSON", function () {
        $r = req(["REQUEST_METHOD" => "POST"], post: ["a" => "1"]);
        expect($r->input("a"))->toBe("1");
    });

    it("reads a lazy body only once", function () {
        $reads = 0;
        $r = new Request(body: function () use (&$reads) {
            $reads++;
            return '{"a":1}';
        });
        $r->json();
        $r->body();
        expect($reads)->toBe(1);
    });
});

describe("headers and cookies", function () {
    it("builds headers from server params without getallheaders()", function () {
        $r = req(["HTTP_X_REQUESTED_WITH" => "XMLHttpRequest", "CONTENT_TYPE" => "text/plain", "CONTENT_LENGTH" => "3", "HTTP_ACCEPT" => "*/*", "SERVER_NAME" => "x"]);
        expect($r->headers())->toBe([
            "X-Requested-With" => "XMLHttpRequest",
            "Content-Type" => "text/plain",
            "Content-Length" => "3",
            "Accept" => "*/*",
        ]);
    });

    it("looks headers up case-insensitively", function () {
        $r = req(["HTTP_ACCEPT_LANGUAGE" => "pl"]);
        expect($r->header("accept-language"))->toBe("pl");
        expect($r->header("ACCEPT-LANGUAGE"))->toBe("pl");
        expect($r->header("x-missing"))->toBeNull();
        expect($r->header("x-missing", "d"))->toBe("d");
    });

    it("reads cookies", function () {
        $r = req(cookies: ["sid" => "abc"]);
        expect($r->cookie("sid"))->toBe("abc");
        expect($r->cookie("none", "d"))->toBe("d");
        expect($r->cookie())->toBe(["sid" => "abc"]);
    });

    it("detects HTTPS", function () {
        expect(req(["HTTPS" => "on"])->secure())->toBeTrue();
        expect(req(["HTTPS" => "off"])->secure())->toBeFalse();
        expect(req(["SERVER_PORT" => 443])->secure())->toBeTrue();
        expect(req(["HTTP_X_FORWARDED_PROTO" => "https"])->secure())->toBeFalse();
        expect(req()->secure())->toBeFalse();
    });
});

describe("uploaded files", function () {
    it("wraps a single file", function () {
        $r = req(files: ["avatar" => ["name" => "../../me.png", "type" => "image/png", "tmp_name" => "/tmp/php1", "error" => 0, "size" => 10]]);
        $f = $r->file("avatar");

        expect($f)->toBeInstanceOf(UploadedFile::class);
        expect($f->ok())->toBeTrue();
        expect($f->clientName())->toBe("me.png");
        expect($f->clientType())->toBe("image/png");
        expect($f->size())->toBe(10);
        expect($f->path())->toBe("/tmp/php1");
    });

    it("normalises multi-file fields into a list", function () {
        $r = req(files: ["photos" => [
            "name" => ["a.jpg", "b.jpg"],
            "type" => ["image/jpeg", "image/jpeg"],
            "tmp_name" => ["/tmp/a", ""],
            "error" => [0, UPLOAD_ERR_NO_FILE],
            "size" => [1, 0],
        ]]);
        $list = $r->file("photos");

        expect($list)->toHaveCount(2);
        expect($list[0]->clientName())->toBe("a.jpg");
        expect($list[1]->ok())->toBeFalse();
        expect($list[1]->error())->toBe(UPLOAD_ERR_NO_FILE);
    });

    it("returns null for a missing field", function () {
        expect(req()->file("none"))->toBeNull();
        expect(req()->files())->toBe([]);
    });

    it("refuses to move a file that was not uploaded in this request", function () {
        $tmp = tempnam(sys_get_temp_dir(), "up");
        (new UploadedFile("x", "text/plain", $tmp, 0, 1))->moveTo(sys_get_temp_dir() . "/moved");
    })->throws(RuntimeException::class, "could not be moved");

    it("refuses to move a failed upload", function () {
        (new UploadedFile("x", "", "", UPLOAD_ERR_PARTIAL, 0))->moveTo("/tmp/x");
    })->throws(RuntimeException::class, "error code 3");
});
