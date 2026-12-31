static Reply *query(NSString *op, NSDictionary *fields) {
    NSMutableDictionary *arguments = [@{@"collection":@"projects"} mutableCopy];
    [arguments addEntriesFromDictionary:fields];
    Reply *reply = call(op, arguments);
    CHECK(!reply.count);
    flush();
    CHECK(reply.count == 1);
    return reply;
}
static Reply *batch(NSArray *rows) { return query(@"batch", @{@"rows":rows}); }
static Reply *get(NSString *key) { return query(@"get", @{@"id":key}); }
static Reply *page(NSString *cursor, id count) {
    return query(@"page", @{@"after":cursor, @"limit":count});
}
static void sql(NSString *path, const char *statement) {
    sqlite3 *db = NULL;
    CHECK(sqlite3_open_v2(path.fileSystemRepresentation, &db, SQLITE_OPEN_READWRITE, NULL) == SQLITE_OK);
    CHECK(sqlite3_exec(db, statement, NULL, NULL, NULL) == SQLITE_OK);
    CHECK(sqlite3_close(db) == SQLITE_OK);
}
static void test(void) {
    NSFileManager *fm = NSFileManager.defaultManager;
    NSString *folder = [fm.currentDirectoryPath stringByAppendingPathComponent:@"Sandbox Ω"];
    NSString *path = [folder stringByAppendingPathComponent:@"surface-documents.db"];
    NSString *other = [fm.currentDirectoryPath stringByAppendingPathComponent:@"other"];
    unsetenv("SURFACE_DATA_DIR");
    reject(get(@"a"), @"missing_data_directory");
    setenv("SURFACE_DATA_DIR", "local", 1);
    reject(get(@"a"), @"missing_data_directory");
    setenv("SURFACE_DATA_DIR", folder.fileSystemRepresentation, 1);
    CHECK([fm createDirectoryAtPath:folder withIntermediateDirectories:NO attributes:nil error:NULL]);
    CHECK([@"intact" writeToFile:other atomically:YES encoding:NSUTF8StringEncoding error:NULL]);
    CHECK(symlink(other.fileSystemRepresentation, path.fileSystemRepresentation) == 0);
    reject(get(@"a"), @"database_error");
    CHECK([@"intact" isEqual:[NSString stringWithContentsOfFile:other encoding:NSUTF8StringEncoding error:NULL]]);
    CHECK(unlink(path.fileSystemRepresentation) == 0);
    expect(get(@"a"), NSNull.null);
    NSDictionary *a = @{@"id":@"a", @"value":@{@"title":@"Задача 🐈", @"ok":@YES}};
    NSDictionary *b = @{@"id":@"b", @"value":@[@0, NSNull.null, @"two"]};
    NSDictionary *erase = @{@"id":@"a", @"value":NSNull.null};
    expect(batch(@[b,a]), @2);
    expect(get(@"a"), a);
    expect(page(@"", @1), @[a]);
    expect(page(@"a", @50), @[b]);
    expect(page(@"b", @20), @[]);
    expect(query(@"get", @{@"collection":@"other", @"id":@"a"}), NSNull.null);
    for (id n in @[@0, @(-1), @51, @1.5, @YES, NSNull.null, @"1"])
        reject(page(@"", n), @"database_error");
    for (id key in @[@"bad key", @"a/b", NSNull.null, @1,
                     [@"x" stringByPaddingToLength:129 withString:@"x" startingAtIndex:0]]) {
        reject(query(@"get", @{@"id":key}), @"database_error");
        reject(query(@"get", @{@"id":@"a", @"collection":key}), @"database_error");
        reject(page(key, @1), @"database_error");
    }
    reject(get(@""), @"database_error");
    reject(query(@"drop", @{}), @"database_error");
    reject(batch(@[]), @"database_error");
    NSMutableArray *many = [NSMutableArray new];
    for (int i = 0; i <= 100; ++i) [many addObject:erase];
    reject(batch(many), @"database_error");
    NSString *large = [@"x" stringByPaddingToLength:32769 withString:@"x" startingAtIndex:0];
    for (id invalid in @[@1, @{}, @{@"id":@"a"}, @{@"id":@"z",@"value":@1}, @{@"id":@"z",@"value":@[large]}]) {
        reject(batch(@[erase, invalid]), @"database_error");
        expect(get(@"a"), a);
    }
    sql(path, "CREATE TRIGGER reject_b BEFORE INSERT ON docs WHEN NEW.id='b' BEGIN SELECT RAISE(ABORT,'error'); END;");
    reject(batch(@[erase,b]), @"database_error");
    expect(page(@"", @50), (@[a,b]));
    sql(path, "DROP TRIGGER reject_b; UPDATE docs SET doc='bad' WHERE id='b';");
    reject(page(@"", @50), @"database_error");
    expect(batch(@[b]), @1);
    sql(path, "UPDATE docs SET doc='123' WHERE id='b';");
    reject(get(@"b"), @"database_error");
    sql(path, "UPDATE docs SET doc=json_array(hex(zeroblob(18000))) WHERE id='b';");
    reject(page(@"", @50), @"database_error");
    expect(batch(@[b]), @1);
    expect(page(@"", @50), (@[a,b]));
    expect(batch(@[erase]), @1);
    expect(batch(@[erase]), @1);
    expect(get(@"a"), NSNull.null);
    expect(get(@"b"), b);
    drain();
    for (int i = 0; i < 2; ++i) {
        Reply *queued = call(@"batch", @{@"collection":@"projects", @"rows":@[a]});
        if (i == 0) {
            fire(30);
            reject(queued, @"timeout");
        } else {
            [NSNotificationCenter.defaultCenter postNotificationName:UIApplicationWillTerminateNotification object:nil];
            reject(queued, @"closed");
        }
        drain();
        CHECK(queued.count == 1);
        expect(get(@"a"), NSNull.null);
        drain();
    }
    Reply *finished = call(@"get", @{@"collection":@"projects", @"id":@"b"});
    fire(0);
    fire(30);
    drain();
    reject(finished, @"timeout");
    expect(get(@"b"), b);
}
