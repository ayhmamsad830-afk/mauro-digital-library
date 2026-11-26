<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Models\ActivityLog;
use App\Models\SitePage;
use App\Validators\ValidationResult;

/**
 *  GET  /admin/pages               the four editable pages and their state per language
 *  GET  /admin/pages/{key}         edit Arabic + English (prefilled with today's text)
 *  POST /admin/pages/{key}         save both languages
 *  POST /admin/pages/{key}/reset   back to the built-in default text (both languages)
 */
final class SitePageController extends AdminController
{
    public function index(Request $request): Response
    {
        $pages = [];
        foreach (SitePage::KEYS as $key) {
            $state = [];
            foreach (SitePage::LOCALES as $loc) {
                $state[$loc] = SitePage::custom($key, $loc);
            }
            $pages[] = ['key' => $key, 'title' => SitePage::defaultTitle($key, locale()), 'url' => SitePage::url($key), 'custom' => $state];
        }
        return $this->adminView('admin/pages/index', ['pageTitle' => __('site_pages.title'), 'pages' => $pages]);
    }

    public function edit(Request $request): Response
    {
        $key = $this->key($request);
        $values = [];
        foreach (SitePage::LOCALES as $loc) {
            $custom = SitePage::custom($key, $loc);
            $values[$loc] = [
                'title' => $custom['title'] ?? SitePage::defaultTitle($key, $loc),
                'body' => $custom['body'] ?? SitePage::defaultBody($key, $loc),
                'custom' => $custom !== null,
                'updated_at' => $custom['updated_at'] ?? null,
            ];
        }
        return $this->adminView('admin/pages/form', [
            'pageTitle' => __('site_pages.edit_title', ['page' => SitePage::defaultTitle($key, locale())]),
            'key' => $key,
            'values' => $values,
            'publicUrl' => SitePage::url($key),
        ]);
    }

    public function update(Request $request): Response
    {
        $key = $this->key($request);
        $errors = [];
        $data = [];
        foreach (SitePage::LOCALES as $loc) {
            $title = trim(is_string($request->input("title_$loc")) ? (string) $request->input("title_$loc") : '');
            $body = trim(str_replace("\r\n", "\n", is_string($request->input("body_$loc")) ? (string) $request->input("body_$loc") : ''));
            if ($title === '') {
                $errors["title_$loc"] = __('validation.required');
            } elseif (mb_strlen($title) > SitePage::TITLE_MAX) {
                $errors["title_$loc"] = __('validation.max', ['max' => SitePage::TITLE_MAX]);
            }
            if ($body === '') {
                $errors["body_$loc"] = __('validation.required');
            } elseif (mb_strlen($body) > SitePage::BODY_MAX) {
                $errors["body_$loc"] = __('validation.max', ['max' => SitePage::BODY_MAX]);
            }
            $data[$loc] = [$title, $body];
        }
        if ($errors) {
            return $this->backWithErrors(route('admin.pages.edit', ['key' => $key]), new ValidationResult([], $errors), $request);
        }
        Database::transaction(function () use ($key, $data, $request): void {
            foreach ($data as $loc => [$title, $body]) {
                SitePage::save($key, $loc, $title, $body, $this->adminId());
            }
            ActivityLog::record($this->adminId(), 'page.updated', 'site_page', null, $key, $request->ip());
        });
        return $this->success(route('admin.pages.edit', ['key' => $key]), __('site_pages.saved'));
    }

    public function reset(Request $request): Response
    {
        $key = $this->key($request);
        Database::transaction(function () use ($key, $request): void {
            foreach (SitePage::LOCALES as $loc) {
                SitePage::reset($key, $loc);
            }
            ActivityLog::record($this->adminId(), 'page.reset', 'site_page', null, $key, $request->ip());
        });
        return $this->success(route('admin.pages.edit', ['key' => $key]), __('site_pages.reset_done'));
    }

    private function key(Request $request): string
    {
        $key = (string) $request->param('key');
        if (!SitePage::valid($key)) {
            throw HttpException::notFound();
        }
        return $key;
    }
}
